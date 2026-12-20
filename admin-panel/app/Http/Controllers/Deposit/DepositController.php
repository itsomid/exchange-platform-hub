<?php

namespace App\Http\Controllers\Deposit;

use App\Exports\DepositExport;
use App\Helpers\DateFormatter;
use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Enums\DepositStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Enums\CurrencyChainEnum;
use App\Models\Transaction;
use App\Models\Currency;
use App\Models\CurrencyChain;
use App\Events\DepositDetected;
use App\Repositories\Interfaces\ExchangeRepositoryInterface;
use App\Services\Exchanges\ExchangeData\ExchangeDataFactory;
use App\Services\Wallet\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class DepositController extends Controller
{
    protected $walletService;

    public function __construct(WalletService $walletService)
    {
        $this->walletService = $walletService;
    }

    public function index()
    {
        $today = now()->toDateString(); // Get today's date

        // Count of today's deposits
        $todayDepositsCount = Deposit::exceptCancelled()->whereDate('created_at', $today)->count();

        $todayDepositsValue = Deposit::with('currency')
            ->exceptCancelled()
            ->whereDate('created_at', $today)// Assuming `currency` has the price
            ->get()
            ->sum(function ($deposit) {
                return $deposit->amount * ($deposit->currency?->exchange_price ?? 0); // Multiply amount by coin price
            });

        $totalDepositsValue = Deposit::with('currency')
            ->exceptCancelled()
            ->get()
            ->sum('usdt_value');
        // First 5 users with the most deposits (considering currency prices)


        $topUsers = Deposit::with(['currency', 'user'])
            ->exceptCancelled()
            ->get()
            ->groupBy('user_id')
            ->map(function ($deposits, $userId) {
                $totalDeposit = $deposits->sum('usdt_value');
                return [
                    'user' => $deposits->first()->user,
                    'totalDeposit' => $totalDeposit,
                ];
            })
            ->sortByDesc('totalDeposit')
            ->take(5);


        $totalTopUsersDeposit = $topUsers->sum('totalDeposit');
//        return $topUsers;

        $deposits = Deposit::filterBy(request()->all())->with(['user','currency','currencyChain', 'transaction', 'transactions'])
            ->when(! request()->filled('status'), fn ($query) => $query->exceptCancelled())
            ->orderBy('id', request()->input('sortById', 'desc'))
            ->paginate(20);

        $currencies = Currency::all();
        $chains = CurrencyChainEnum::cases();

        return view('dashboard.deposits.index', [
            'deposits' => $deposits,
            'todayDepositsValue' => $todayDepositsValue,
            'totalDepositsValue' => $totalDepositsValue,
            'todayDepositsCount' => $todayDepositsCount,
            'totalTopUsersDeposit' => $totalTopUsersDeposit,
            'topUsers' => $topUsers,
            'currencies' => $currencies,
            'chains' => $chains,
        ]);
    }

    public function excelExport(Request $request)
    {
        $from = $request->get('from_id');
        $to = $request->get('to_id');
        $filename = 'deposits_' . $from . '_' . $to;

        $depositQuery = Deposit::orderBy('id')->filterBy(request()->all());
        if (! $request->filled('status')) {
            $depositQuery->exceptCancelled();
        }
        if ($request->get('from_id') && $request->get('to_id')) {
            $depositQuery->where('id', '>=', $request->from_id)
                ->where('id', '<=', $request->to_id);
        }
        $deposits = $depositQuery->get();

        $deposits = $deposits->map(function (Deposit $deposit) {

            return [
                $deposit->id,
                $deposit->user->email,
                $deposit->currency_symbol,
                $deposit->currencyChain->chain_name,
                formatNumberTrimZeros($deposit->amount),
                formatNumberTrimZeros($deposit->usdt_value),
                $deposit->address,
                $deposit->transaction_hash,
                DateFormatter::convertToPersianDate($deposit->created_at,'%Y/%m/%d H:i:s'),
                DateFormatter::convertToPersianDate($deposit->confirmed_at,'%Y/%m/%d H:i:s'),
                $deposit->status->label(),
                $deposit->type?->label(),
                $deposit->description ,
            ];
        });

        return Excel::download(new DepositExport($deposits), $filename . '.xlsx');
    }

    /**
     * Price of the deposited coin on the active reference exchange when the deposit was recorded.
     * Only shown to the admin; setPrice() stores it.
     */
    public function referencePrice(Deposit $deposit, ExchangeRepositoryInterface $exchangeRepository): JsonResponse
    {
        $exchange = $exchangeRepository->getActiveExchange();
        if (! $exchange) {
            return response()->json(['message' => 'صرافی مرجع فعالی وجود ندارد. قیمت را دستی وارد کنید.'], 422);
        }

        try {
            $price = ExchangeDataFactory::make($exchange->slug)->fetchPriceAt($deposit->currency_symbol . 'USDT', $deposit->created_at);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => "قیمت {$deposit->currency_symbol} در زمان این واریز از {$exchange->name} دریافت نشد. قیمت را دستی وارد کنید."], 422);
        }

        return response()->json(['price' => $price, 'exchange' => $exchange->name]);
    }

    /**
     * Set the price of a deposit whose currency had no market when it was recorded
     */
    public function setPrice(Request $request, Deposit $deposit): JsonResponse
    {
        $price = $request->validate([
            'price' => ['required', 'numeric', 'decimal:0,18', 'gt:0', 'lt:1000000000'],
        ], [
            'price.required' => 'قیمت را وارد کنید.',
            'price.numeric' => 'قیمت باید عدد باشد.',
            'price.decimal' => 'قیمت حداکثر می‌تواند ۱۸ رقم اعشار داشته باشد.',
            'price.gt' => 'قیمت باید بیشتر از صفر باشد.',
            'price.lt' => 'قیمت وارد شده بیش از حد بزرگ است.',
        ])['price'];

        $saved = DB::transaction(function () use ($deposit, $price) {
            $deposit = Deposit::query()->lockForUpdate()->findOrFail($deposit->id);
            if (! $deposit->needsPrice()) {
                return false;
            }

            $deposit->update([
                'usdt_value' => bcmul($deposit->amount, $price, 8),
                'description' => ($deposit->description ? $deposit->description . ' | ' : '') . "قیمت {$price} USDT توسط ادمین " . auth()->user()->fullname() . ' ثبت شد',
            ]);
            Transaction::query()->where('deposit_id', $deposit->id)->whereNull('coin_price')->update(['coin_price' => $price]);

            return true;
        });

        return $saved
            ? response()->json(['message' => 'قیمت با موفقیت ثبت شد.'])
            : response()->json(['message' => 'قیمت این واریز قبلاً ثبت شده است.'], 422);
    }

    /**
     * Approve a too_small deposit and add it to user's balance
     */
    public function approve(Deposit $deposit)
    {
        // Check if deposit status is TOO_SMALL
        if ($deposit->status !== DepositStatusEnum::TOO_SMALL) {
            return redirect()->back()->with('error', 'فقط واریزی‌های کمتر از حد مجاز قابل تایید هستند.');
        }

        DB::beginTransaction();
        try {
            $adminName = auth()->user()->fullname() ?? auth()->user()->username ?? 'ادمین';
            
            // Update deposit status to CONFIRMED
            $deposit->update([
                'status' => DepositStatusEnum::CONFIRMED,
                'confirmed_at' => now(),
                'description' => ($deposit->description ? $deposit->description . ' | ' : '') . 'تایید شده توسط ادمین ' . $adminName . ' به علت پایین بودن از حد مجاز',
            ]);

            // Get wallet before increasing balance
            $wallet = $deposit->wallet;
            if (!$wallet) {
                throw new \Exception('کیف پول کاربر یافت نشد');
            }

            $balanceBeforeIncrease = $wallet->balance;

            // Increase user wallet balance
            $increased = $this->walletService->increaseBalance(
                $deposit->user_id,
                $deposit->currency_symbol,
                $deposit->amount
            );

            if (!$increased) {
                throw new \Exception('خطا در افزایش موجودی کیف پول');
            }

            // Refresh wallet to get updated balance
            $wallet->refresh();

            // Create transaction record
            Transaction::create([
                'user_id' => $deposit->user_id,
                'wallet_id' => $wallet->id,
                'deposit_id' => $deposit->id,
                'amount' => $deposit->amount,
                'balance' => $balanceBeforeIncrease,
                'coin_price' => $deposit->currency?->realExchangePrice()
                    // No market, but an admin may have set this deposit's price already.
                    ?? ($deposit->usdt_value > 0 ? bcdiv($deposit->usdt_value, $deposit->amount, 18) : null),
                'type' => TransactionTypeEnum::DEPOSIT,
                'subtype' => TransactionSubTypeEnum::USER_INITIATED,
                'status' => TransactionStatusEnum::SUCCESS,
                'description' => 'واریز تایید شده توسط ادمین ' . $adminName . ' - آدرس: ' . $deposit->address . ($deposit->transaction_hash ? ' | هش: ' . $deposit->transaction_hash : ''),
                'admin_description' => 'تایید واریزی کمتر از حد مجاز توسط ادمین ' . $adminName
            ]);

            DB::commit();

            DepositDetected::dispatch($deposit->user_id, [
                'currency' => $deposit->currency_symbol,
                'amount' => $deposit->amount,
                'tx_hash' => $deposit->transaction_hash,
                'status' => 'confirmed',
            ]);

            return redirect()->back()->with('success', 'واریزی با موفقیت تایید و به حساب کاربر اضافه شد.');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'خطا در تایید واریزی: ' . $e->getMessage());
        }
    }
}
