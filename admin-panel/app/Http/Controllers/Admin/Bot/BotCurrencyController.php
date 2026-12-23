<?php

namespace App\Http\Controllers\Admin\Bot;

use App\Exports\BotCurrencyExport;
use App\Http\Controllers\Controller;
use App\Models\Bot\BotBuyExecution;
use App\Models\Bot\BotCurrencyCancellation;
use App\Models\Bot\BotSellOrder;
use App\Models\Bot\BotSignal;
use App\Models\Bot\BotTradeSettlement;
use App\Models\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * "Cancel by coin" page: every coin ever bought in bot orders with its
 * aggregate position, plus the history of admin coin-cancel runs. The cancel
 * itself is proxied to api-service (BotOrderController::currencyCancel*).
 */
class BotCurrencyController extends Controller
{
    public function index(): View
    {
        return view('dashboard.bot.currencies.index', [
            'rows' => $this->buildCurrencyRows(),
            'cancellations' => $this->recentCancellations(),
        ]);
    }

    public function exportExcel(): BinaryFileResponse
    {
        $filename = 'bot_currencies_'.now()->format('Y-m-d_His').'.xlsx';

        return Excel::download(new BotCurrencyExport($this->buildCurrencyRows()), $filename);
    }

    public function cancellationStatus(BotCurrencyCancellation $cancellation): JsonResponse
    {
        $cancellation->failIfOrphaned();
        $cancellation->load('currency');

        return response()->json(['ok' => true, 'cancellation' => $cancellation->toAdminArray()]);
    }

    private function buildCurrencyRows(): Collection
    {
        // Aggregate each table on its own index first, then join the grouped
        // rows. Joining every sell tier to bot_buy_executions reads that
        // table's JSON snapshot once per tier and is what timed the page out.
        $buys = $this->buyAggregates();
        $sells = $this->sellAggregates();
        $realized = $this->realizedAggregates();

        $inFlight = BotBuyExecution::query()
            ->whereIn('status', ['PENDING', 'BUYING'])
            ->groupBy('currency_id')
            ->selectRaw('currency_id, COUNT(*) as c')
            ->pluck('c', 'currency_id');

        $signals = BotSignal::query()->pluck('is_active', 'currency_id');

        $running = BotCurrencyCancellation::query()
            ->whereIn('status', [BotCurrencyCancellation::STATUS_PENDING, BotCurrencyCancellation::STATUS_RUNNING])
            ->get()
            ->reject(fn (BotCurrencyCancellation $c) => $c->failIfOrphaned())
            ->keyBy('currency_id');

        return Currency::query()
            ->whereIn('id', $buys->keys())
            ->get()
            ->map(function (Currency $currency) use ($buys, $sells, $realized, $inFlight, $signals, $running) {
                $b = $buys[$currency->id];
                $s = $sells[$currency->id] ?? null;
                $r = $realized[$currency->id] ?? null;

                $symbol = strtoupper((string) $currency->symbol);
                $price = (float) (cache("market:price:{$symbol}USDT") ?? 0);
                $totalBought = (float) $b->total_bought;
                $openAmount = (float) ($s->open_amount ?? 0);
                $openCost = (float) ($s->open_cost ?? 0);
                $openValue = $price > 0 ? $openAmount * $price : null;

                return (object) [
                    'currency' => $currency,
                    'symbol' => $symbol,
                    'price' => $price > 0 ? $price : null,
                    'signal_active' => $signals->has($currency->id) ? (bool) $signals[$currency->id] : null,
                    'users_count' => (int) $b->users_count,
                    'orders_count' => (int) $b->orders_count,
                    'total_allocated' => (float) $b->total_allocated,
                    'total_bought' => $totalBought,
                    'avg_buy_price' => $totalBought > 0 ? (float) $b->total_cost / $totalBought : null,
                    'buy_fee' => (float) $b->buy_fee,
                    'open_tiers' => (int) ($s->open_tiers ?? 0),
                    'coinex_open_tiers' => (int) ($s->coinex_open_tiers ?? 0),
                    'filled_tiers' => (int) ($s->filled_tiers ?? 0),
                    'canceled_tiers' => (int) ($s->canceled_tiers ?? 0),
                    'open_users' => (int) ($s->open_users ?? 0),
                    'open_orders' => (int) ($s->open_orders ?? 0),
                    'open_amount' => $openAmount,
                    'open_cost' => $openCost,
                    'open_value' => $openValue,
                    'unrealized_pnl' => $openValue !== null ? $openValue - $openCost : null,
                    'realized_pnl' => (float) ($r->realized_pnl ?? 0),
                    'performance_fee' => (float) ($r->performance_fee ?? 0),
                    'in_flight' => (int) ($inFlight[$currency->id] ?? 0),
                    'running' => $running[$currency->id] ?? null,
                ];
            })
            ->sortBy([
                fn ($a, $b) => ($b->open_tiers > 0) <=> ($a->open_tiers > 0),
                fn ($a, $b) => $b->open_cost <=> $a->open_cost,
                fn ($a, $b) => $b->total_allocated <=> $a->total_allocated,
            ])
            ->values();
    }

    private function buyAggregates(): Collection
    {
        $money = BotBuyExecution::query()
            ->whereIn('status', ['BOUGHT', 'CLOSED'])
            ->groupBy('currency_id')
            ->selectRaw('currency_id')
            ->selectRaw('SUM(allocated_usdt) as total_allocated')
            ->selectRaw('SUM(filled_amount) as total_bought')
            ->selectRaw('SUM(filled_amount * avg_buy_price) as total_cost')
            ->selectRaw('SUM(buy_ref_exchange_fee) as buy_fee')
            ->get()
            ->keyBy('currency_id');

        $perOrder = BotBuyExecution::query()
            ->whereIn('status', ['BOUGHT', 'CLOSED'])
            ->groupBy('currency_id', 'bot_order_id')
            ->select('currency_id', 'bot_order_id');

        $counts = DB::query()
            ->fromSub($perOrder, 'bought')
            ->join('bot_orders', 'bot_orders.id', '=', 'bought.bot_order_id')
            ->groupBy('bought.currency_id')
            ->selectRaw('bought.currency_id')
            ->selectRaw('COUNT(DISTINCT bot_orders.user_id) as users_count')
            ->selectRaw('COUNT(DISTINCT bought.bot_order_id) as orders_count')
            ->get()
            ->keyBy('currency_id');

        return $money->map(function ($row) use ($counts) {
            $count = $counts->get($row->currency_id);
            $row->users_count = (int) ($count->users_count ?? 0);
            $row->orders_count = (int) ($count->orders_count ?? 0);

            return $row;
        });
    }

    private function sellAggregates(): Collection
    {
        $perExecution = BotSellOrder::query()
            ->groupBy('bot_buy_execution_id')
            ->select('bot_buy_execution_id')
            ->selectRaw("SUM(CASE WHEN status = 'OPEN' THEN 1 ELSE 0 END) as open_tiers")
            ->selectRaw("SUM(CASE WHEN status = 'OPEN' AND exchange = '".BotSellOrder::EXCHANGE_COINEX."' THEN 1 ELSE 0 END) as coinex_open_tiers")
            ->selectRaw("SUM(CASE WHEN status = 'FILLED' THEN 1 ELSE 0 END) as filled_tiers")
            ->selectRaw("SUM(CASE WHEN status = 'CANCELED' THEN 1 ELSE 0 END) as canceled_tiers")
            ->selectRaw("SUM(CASE WHEN status = 'OPEN' THEN amount_to_sell ELSE 0 END) as open_amount");

        return DB::query()
            ->fromSub($perExecution, 'sells')
            ->join('bot_buy_executions', 'bot_buy_executions.id', '=', 'sells.bot_buy_execution_id')
            ->leftJoin('bot_orders', function ($join) {
                $join->on('bot_orders.id', '=', 'bot_buy_executions.bot_order_id')
                    ->where('sells.open_tiers', '>', 0);
            })
            ->groupBy('bot_buy_executions.currency_id')
            ->selectRaw('bot_buy_executions.currency_id')
            ->selectRaw('SUM(sells.open_tiers) as open_tiers')
            ->selectRaw('SUM(sells.coinex_open_tiers) as coinex_open_tiers')
            ->selectRaw('SUM(sells.filled_tiers) as filled_tiers')
            ->selectRaw('SUM(sells.canceled_tiers) as canceled_tiers')
            ->selectRaw('SUM(sells.open_amount) as open_amount')
            ->selectRaw('SUM(sells.open_amount * bot_buy_executions.avg_buy_price) as open_cost')
            ->selectRaw('COUNT(DISTINCT bot_orders.user_id) as open_users')
            ->selectRaw('COUNT(DISTINCT bot_orders.id) as open_orders')
            ->get()
            ->keyBy('currency_id');
    }

    private function realizedAggregates(): Collection
    {
        $perExecution = BotTradeSettlement::query()
            ->groupBy('bot_buy_execution_id')
            ->select('bot_buy_execution_id')
            ->selectRaw('SUM(net_pnl) as realized_pnl')
            ->selectRaw('SUM(performance_fee) as performance_fee');

        return DB::query()
            ->fromSub($perExecution, 'settled')
            ->join('bot_buy_executions', 'bot_buy_executions.id', '=', 'settled.bot_buy_execution_id')
            ->groupBy('bot_buy_executions.currency_id')
            ->selectRaw('bot_buy_executions.currency_id')
            ->selectRaw('SUM(settled.realized_pnl) as realized_pnl')
            ->selectRaw('SUM(settled.performance_fee) as performance_fee')
            ->get()
            ->keyBy('currency_id');
    }

    private function recentCancellations(): Collection
    {
        return BotCurrencyCancellation::with('currency')
            ->latest('id')
            ->limit(20)
            ->get();
    }
}
