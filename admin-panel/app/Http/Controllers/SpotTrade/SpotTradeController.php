<?php

namespace App\Http\Controllers\SpotTrade;

use App\Enums\RefExchangeSellStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Exchange;
use App\Models\SpotTrade;
use App\Models\Market;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use App\Services\Exchanges\ExchangeService;
use Illuminate\Http\Request;
use App\Models\TradingCommission;

class SpotTradeController extends Controller
{
    public function index()
    {
        $query = SpotTrade::filterBy(request()->all())->with([
            'market.activeExchangePrice.exchange',
            'market.baseCurrency',
            'makerOrder.user',
            'takerOrder.user',
            'commission',
            'refExchangeTransaction.exchange',
            'refExchangeTransaction.admin',
        ]);

        // Handle sorting
        if (request()->has('sortByTradeValue')) {
            // Sort by trade value (price * quantity)
            $sortDirection = request()->input('sortByTradeValue', 'desc');
            $query->selectRaw('spot_trades.*, (price * quantity) as trade_value')
                ->orderBy('trade_value', $sortDirection);
        } elseif (request()->has('sortByQuantity')) {
            // Sort by quantity
            $sortDirection = request()->input('sortByQuantity', 'desc');
            $query->orderBy('quantity', $sortDirection);
        } else {
            // Default sorting by ID
            $query->orderBy('id', request()->input('sortById', 'desc'));
        }

        $spotTrades = $query->paginate(50);

        // Calculate commission values for each trade
        $spotTrades->each(function ($trade) {
            if ($trade->commission) {
                $commissionValues = $this->calculateCommissionValues($trade, $trade->commission);
                $trade->maker_commission_value = $commissionValues['maker_commission_value'];
                $trade->taker_commission_value = $commissionValues['taker_commission_value'];
                $trade->total_commission_value = $commissionValues['total_commission_value'];
            }
        });

        // Get all markets for the filter dropdown
        $markets = Market::where('is_active', true)
            ->get(['id', 'base_currency', 'quote_currency']);

        return view('dashboard.spot_trade.index', [
            'spotTrades' => $spotTrades,
            'markets' => $markets,
            'activeRefExchange' => Exchange::query()->where('is_active', true)->first(),
            'manualRefTradeIds' => $this->manualRefExchangeTradeIds($spotTrades->getCollection()),
        ]);
    }

    public function excelExport(Request $request)
    {
        $from = $request->get('from_id');
        $to = $request->get('to_id');
        $filename = 'spot_trades_' . $from . '_' . $to;

        $spotTradeQuery = SpotTrade::orderBy('id')->filterBy(request()->all())->with([
            'market',
            'makerOrder.user',
            'takerOrder.user',
            'commission'
        ]);

        if ($request->get('from_id') && $request->get('to_id')) {
            $spotTradeQuery->where('id', '>=', $request->from_id)
                ->where('id', '<=', $request->to_id);
        }

        $spotTrades = $spotTradeQuery->get();

        $spotTrades = $spotTrades->map(function ($trade) {
            // Calculate commission values
            $commissionValues = [
                'maker_commission_value' => 0,
                'taker_commission_value' => 0,
                'total_commission_value' => 0
            ];

            if ($trade->commission) {
                $commissionValues = $this->calculateCommissionValues($trade, $trade->commission);
            }

            return [
                $trade->id,
                $trade->market->base_currency . '/' . $trade->market->quote_currency,
                $trade->makerOrder->user->email,
                $trade->takerOrder->user->email,
                formatNumberTrimZeros($trade->quantity),
                formatNumberTrimZeros($trade->price),
                formatNumberTrimZeros(bcmul($trade->quantity, $trade->price, 8)),
                formatNumberTrimZeros($commissionValues['maker_commission_value']),
                formatNumberTrimZeros($commissionValues['taker_commission_value']),
                formatNumberTrimZeros($commissionValues['total_commission_value']),
                $trade->makerOrder->side->label(),
                $trade->takerOrder->side->label(),
                $trade->makerOrder->status->label(),
                $trade->takerOrder->status->label(),
                $trade->created_at,
            ];
        });

        return \Maatwebsite\Excel\Facades\Excel::download(new \App\Exports\SpotTradeExport($spotTrades), $filename . '.xlsx');
    }

    public function calculateCommissionValues(SpotTrade $trade, TradingCommission $commission)
    {


        if ($commission->maker_commission_currency !== 'USDT') {

            $makerCommissionValue = bcmul($commission->maker_commission_amount, $trade->price, 8);

            $takerCommissionValue = $commission->taker_commission_amount;
        } else {

            $makerCommissionValue = $commission->maker_commission_amount;

            $takerCommissionValue = bcmul($commission->taker_commission_amount, $trade->price, 8);
        }

        // Total commission value in USDT
        $totalCommissionValue = bcadd($makerCommissionValue, $takerCommissionValue, 8);

        return [
            'maker_commission_value' => $makerCommissionValue,
            'taker_commission_value' => $takerCommissionValue,
            'total_commission_value' => $totalCommissionValue
        ];
    }

    public function triggerRefExchangeSell(int $spotTradeId, ExchangeService $exchangeService)
    {
        $spotTrade = SpotTrade::with(['makerOrder', 'takerOrder'])->findOrFail($spotTradeId);
        $isBuy = $spotTrade->refExchangeHedgeSide() === 'buy';
        $action = $isBuy ? 'خرید' : 'فروش';

        if ($spotTrade->ref_exchange_sell_status !== RefExchangeSellStatusEnum::PENDING) {
            return response()->json([
                'success' => false,
                'message' => "این معامله در وضعیت مناسب برای {$action} در صرافی مرجع نیست.",
            ], 400);
        }

        $adminId = auth()->id() ? (int) auth()->id() : null;

        $result = $isBuy
            ? $exchangeService->triggerRefExchangeBuyForSpotTrade($spotTradeId, $adminId)
            : $exchangeService->triggerRefExchangeSellForSpotTrade($spotTradeId, $adminId);

        return response()->json([
            'success' => $result->isSuccess(),
            'message' => $result->getMessage(),
        ], $result->isSuccess() ? 200 : 400);
    }

    public function resetRefExchangeSellStatus(int $spotTradeId)
    {
        $spotTrade = SpotTrade::findOrFail($spotTradeId);

        if ($spotTrade->ref_exchange_sell_status !== RefExchangeSellStatusEnum::FAILED) {
            return response()->json([
                'success' => false,
                'message' => 'فقط معاملات ناموفق قابل ریست هستند.',
            ], 400);
        }

        $spotTrade->update(['ref_exchange_sell_status' => RefExchangeSellStatusEnum::PENDING]);

        return response()->json([
            'success' => true,
            'message' => 'وضعیت معامله به "در انتظار" تغییر یافت. می‌توانید مجدداً تلاش کنید.',
        ]);
    }

    public function updateNote(Request $request, SpotTrade $spotTrade)
    {
        $request->validate(['notes' => 'nullable|string|max:5000']);
        $spotTrade->update(['notes' => $request->input('notes')]);

        return response()->json(['success' => true, 'message' => 'نوت با موفقیت ذخیره شد.']);
    }

    /**
     * Past manual fills only say «دستی» on the ledger. The acting admin was not stored.
     *
     * @param  Collection<int, SpotTrade>  $trades
     * @return array<int, int>
     */
    private function manualRefExchangeTradeIds(Collection $trades): array
    {
        $ids = $trades
            ->filter(fn (SpotTrade $trade) => $trade->refExchangeTransaction && ! $trade->refExchangeTransaction->admin_id)
            ->pluck('id');

        if ($ids->isEmpty()) {
            return [];
        }

        return Transaction::query()
            ->whereIn('spot_trade_id', $ids)
            ->where('description', 'like', '%دستی%')
            ->pluck('spot_trade_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
