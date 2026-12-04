<?php

namespace App\Http\Controllers\Admin;

use App\Enums\DepositStatusEnum;
use App\Enums\OTCOrderStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Enums\WithdrawalStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\Deposit;
use App\Models\ExchangeAssetsWithdrawal;
use App\Models\ExchangeTransaction;
use App\Models\Market;
use App\Models\OTCOrder;
use App\Models\SpotBotSetting;
use App\Models\SpotTrade;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Services\Dashboard\PendingActionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Admin dashboard. The page itself runs no query: every box loads its own
 * small AJAX endpoint, so the page paints at once and boxes fill as they arrive.
 * Heavy aggregates are cached for CACHE_TTL seconds; amounts are converted to
 * USDT with one cached price map instead of a price lookup per row.
 */
class HomeController extends Controller
{
    private const CACHE_TTL = 60;

    private const FINANCIAL_TYPES = [
        'withdrawals', 'deposits', 'otc_fees', 'spot_fees', 'withdrawal_fees',
        'ref_buys', 'ref_sells', 'ref_withdrawals',
    ];

    private const PERIODS = ['today' => 0, '7d' => 6, '30d' => 29, 'all' => null];

    protected int $exchangeUserId;

    public function __construct(private readonly PendingActionService $pendingActions)
    {
        $this->exchangeUserId = (int) config('bitexroom.user_id', 1);
    }

    public function index()
    {
        return view('dashboard.home.index');
    }

    public function getUserStats(): JsonResponse
    {
        $data = Cache::remember('dashboard:users', self::CACHE_TTL, function () {
            $days = $this->days(14);
            $daily = User::query()
                ->where('created_at', '>=', now()->subDays(13)->startOfDay())
                ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
                ->groupByRaw('DATE(created_at)')
                ->pluck('total', 'day');

            $series = $days->map(fn ($d) => (int) ($daily[$d['date']] ?? 0));
            $thisWeek = $series->slice(7)->sum();
            $lastWeek = $series->take(7)->sum();

            return [
                'total' => User::count(),
                'today' => $series->last(),
                'thisWeek' => $thisWeek,
                'lastWeek' => $lastWeek,
                'change' => $this->change($thisWeek, $lastWeek),
                'labels' => $days->slice(7)->pluck('label')->values(),
                'series' => $series->slice(7)->values(),
            ];
        });

        // Live, never cached.
        $data['online'] = User::online()->count();

        return response()->json($data);
    }

    public function getTradingVolume(): JsonResponse
    {
        return response()->json(Cache::remember('dashboard:trading-volume', self::CACHE_TTL, function () {
            $days = $this->days(7);
            $spot = $this->dailyVolume(SpotTrade::query(), $days);
            $otc = $this->dailyVolume(
                OTCOrder::query()->withoutGlobalScope('withTotalValue')->where('status', OTCOrderStatusEnum::SUCCESS),
                $days
            );

            $total = $days->map(fn ($d) => $spot[$d['date']] + $otc[$d['date']]);
            $today = $days->last()['date'];
            $yesterday = $days->get($days->count() - 2)['date'];

            return [
                'todaySpot' => round($spot[$today], 2),
                'todayOtc' => round($otc[$today], 2),
                'today' => round($total[$days->count() - 1], 2),
                'yesterday' => round($total[$days->count() - 2], 2),
                'change' => $this->change($total->last(), $total[$days->count() - 2]),
                'week' => round($total->sum(), 2),
                'labels' => $days->pluck('label'),
                'series' => $total->map(fn ($v) => round($v, 2))->values(),
            ];
        }));
    }

    public function getRevenue(): JsonResponse
    {
        return response()->json(Cache::remember('dashboard:revenue', self::CACHE_TTL, function () {
            $days = $this->days(7);
            $prices = $this->prices();

            $rows = $this->revenueQuery()
                ->where('transactions.created_at', '>=', now()->subDays(6)->startOfDay())
                ->selectRaw('transactions.subtype as subtype, wallets.currency_symbol as symbol, DATE(transactions.created_at) as day, SUM(ABS(transactions.amount)) as amount')
                ->groupByRaw('transactions.subtype, wallets.currency_symbol, DATE(transactions.created_at)')
                ->get();

            $byDay = $days->mapWithKeys(fn ($d) => [$d['date'] => 0.0])->all();
            $todayBySource = [];
            $today = $days->last()['date'];

            foreach ($rows as $row) {
                $usdt = (float) $row->amount * ($prices[$row->symbol] ?? 0);
                $byDay[$row->day] = ($byDay[$row->day] ?? 0) + $usdt;

                if ($row->day === $today) {
                    // `subtype` is cast to TransactionSubTypeEnum, which cannot be an array key.
                    $source = $row->subtype->value;
                    $todayBySource[$source] = ($todayBySource[$source] ?? 0) + $usdt;
                }
            }

            $series = collect($byDay)->values();
            $labels = [
                TransactionSubTypeEnum::OTC->value => 'OTC',
                TransactionSubTypeEnum::SPOT->value => 'Spot',
                TransactionSubTypeEnum::EXCHANGE_WITHDRAWAL_FEE->value => 'برداشت',
                TransactionSubTypeEnum::STOCK->value => 'سهام',
            ];

            return [
                'today' => round($series->last(), 2),
                'yesterday' => round($series[$series->count() - 2], 2),
                'change' => $this->change($series->last(), $series[$series->count() - 2]),
                'week' => round($series->sum(), 2),
                'sources' => collect($labels)->map(fn ($label, $key) => [
                    'label' => $label,
                    'value' => round($todayBySource[$key] ?? 0, 2),
                ])->values(),
                'labels' => $days->pluck('label'),
                'series' => $series->map(fn ($v) => round($v, 2)),
            ];
        }));
    }

    public function getPendingActions(): JsonResponse
    {
        $groups = $this->pendingActions->summary(auth('admin')->user());

        return response()->json([
            'groups' => $groups,
            'total' => array_sum(array_column($groups, 'count')),
        ]);
    }

    public function getPendingActionItems(string $type): JsonResponse
    {
        abort_unless(array_key_exists($type, PendingActionService::TYPES), 404);
        abort_unless($this->pendingActions->canSee(auth('admin')->user(), $type), 403);

        return response()->json($this->pendingActions->items($type));
    }

    public function getCashFlow(): JsonResponse
    {
        return response()->json(Cache::remember('dashboard:cash-flow', self::CACHE_TTL, function () {
            $days = $this->days(14);
            $deposits = $this->dailyFlow(Deposit::query()->where('status', DepositStatusEnum::CONFIRMED), $days);
            $withdrawals = $this->dailyFlow(Withdrawal::query()->where('status', WithdrawalStatusEnum::COMPLETED), $days);
            $net = $deposits->map(fn ($v, $i) => round($v - $withdrawals[$i], 2));

            return [
                'labels' => $days->pluck('label'),
                'deposits' => $deposits,
                'withdrawals' => $withdrawals,
                'net' => $net,
                'todayDeposits' => $deposits->last(),
                'todayWithdrawals' => $withdrawals->last(),
                'totalDeposits' => round($deposits->sum(), 2),
                'totalWithdrawals' => round($withdrawals->sum(), 2),
                'totalNet' => round($net->sum(), 2),
            ];
        }));
    }

    public function getTopTradingPairs(): JsonResponse
    {
        return response()->json(Cache::remember('dashboard:top-pairs', self::CACHE_TTL, function () {
            $from = now()->subDays(7);

            return [
                'spotPairs' => $this->topPairs(SpotTrade::query()->where('created_at', '>=', $from)),
                'otcPairs' => $this->topPairs(
                    OTCOrder::query()->withoutGlobalScope('withTotalValue')
                        ->where('status', OTCOrderStatusEnum::SUCCESS)
                        ->where('created_at', '>=', $from)
                ),
            ];
        }));
    }

    public function getOtcSplit(): JsonResponse
    {
        return response()->json(Cache::remember('dashboard:otc-split', self::CACHE_TTL, function () {
            $prices = $this->prices();
            $markets = $this->markets();

            $rows = OTCOrder::query()->withoutGlobalScope('withTotalValue')
                ->where('status', OTCOrderStatusEnum::SUCCESS)
                ->where('created_at', '>=', now()->subDays(7))
                ->selectRaw('type, market_id, COUNT(*) as trades, SUM(quantity * price) as volume')
                ->groupBy('type', 'market_id')
                ->get();

            $split = ['buy' => ['count' => 0, 'volume' => 0.0], 'sell' => ['count' => 0, 'volume' => 0.0]];
            foreach ($rows as $row) {
                $type = $row->type->value;
                $quote = $markets[$row->market_id]['quote'] ?? null;
                $split[$type]['count'] += (int) $row->trades;
                $split[$type]['volume'] += (float) $row->volume * ($prices[$quote] ?? 1);
            }

            return collect($split)->map(fn ($s) => ['count' => $s['count'], 'volume' => round($s['volume'], 2)]);
        }));
    }

    public function getUserAssets(): JsonResponse
    {
        return response()->json(Cache::remember('dashboard:user-assets', self::CACHE_TTL, function () {
            $prices = $this->prices();
            $logos = $this->logos();
            $excluded = $this->nonCustomerUserIds();

            // `balance` already includes `locked_balance` (deduct-at-completion model).
            $userBalances = Wallet::query()
                ->whereNotIn('user_id', $excluded)
                ->selectRaw('currency_symbol, SUM(balance) as total, SUM(locked_balance) as locked, SUM(CASE WHEN balance > 0 THEN 1 ELSE 0 END) as holders')
                ->groupBy('currency_symbol')
                ->get()
                ->keyBy('currency_symbol');

            $exchangeBalances = Wallet::query()
                ->where('user_id', $this->exchangeUserId)
                ->pluck('balance', 'currency_symbol');

            $rows = $userBalances->map(function ($row, $symbol) use ($prices, $logos) {
                $price = $prices[$symbol] ?? 0;

                return [
                    'symbol' => $symbol,
                    'logo' => $logos[$symbol] ?? Currency::logoUrl(null),
                    'amount' => formatNumberTrimZeros($row->total),
                    'usdt' => round((float) $row->total * $price, 2),
                    'lockedUsdt' => round((float) $row->locked * $price, 2),
                    'holders' => (int) $row->holders,
                ];
            })->filter(fn ($r) => $r['usdt'] > 0)->sortByDesc('usdt')->values();

            $total = $rows->sum('usdt');
            $exchangeTotal = $exchangeBalances->reduce(
                fn ($sum, $balance, $symbol) => $sum + (float) $balance * ($prices[$symbol] ?? 0),
                0.0
            );

            return [
                'total' => round($total, 2),
                'locked' => round($rows->sum('lockedUsdt'), 2),
                // Informational: user deposits are not credited to the exchange wallet, so this is not a coverage figure.
                'exchangeTotal' => round($exchangeTotal, 2),
                'holders' => Wallet::query()->whereNotIn('user_id', $excluded)->where('balance', '>', 0)->distinct()->count('user_id'),
                'currencies' => $rows->take(8)->map(fn ($r) => $r + [
                    'share' => $total > 0 ? round($r['usdt'] / $total * 100, 1) : 0,
                ])->values(),
            ];
        }));
    }

    public function getFinancialSummary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => 'nullable|in:' . implode(',', self::FINANCIAL_TYPES),
            'period' => 'nullable|in:' . implode(',', array_keys(self::PERIODS)),
        ]);
        $type = $validated['type'] ?? 'withdrawals';
        $period = $validated['period'] ?? 'all';

        $data = Cache::remember("dashboard:financial:{$type}:{$period}", self::CACHE_TTL, function () use ($type, $period) {
            $from = self::PERIODS[$period] === null ? null : now()->subDays(self::PERIODS[$period])->startOfDay();
            $rows = $this->financialRows($type, $from);

            $prices = $this->prices();
            $logos = $this->logos();

            $items = $rows->map(function ($row) use ($prices, $logos) {
                $usdt = $row['usdt'] ?? (float) $row['amount'] * ($prices[$row['symbol']] ?? 0);

                return [
                    'symbol' => $row['symbol'],
                    'logo' => $logos[$row['symbol']] ?? Currency::logoUrl(null),
                    'amount' => formatNumberTrimZeros($row['amount']),
                    'usdt' => round($usdt, 2),
                    'count' => (int) $row['count'],
                ];
            })->sortByDesc('usdt')->values();

            $total = $items->sum('usdt');

            return [
                'total' => round($total, 2),
                'count' => $items->sum('count'),
                'items' => $items->map(fn ($i) => $i + ['share' => $total > 0 ? round($i['usdt'] / $total * 100, 1) : 0]),
            ];
        });

        return response()->json($data);
    }

    /** Rows of [symbol, amount, count, usdt?] for one financial-summary tab. */
    private function financialRows(string $type, ?Carbon $from): Collection
    {
        $since = fn ($query, string $column = 'created_at') => $from ? $query->where($column, '>=', $from) : $query;
        $grouped = fn ($query, string $symbol, string $amount, string $created = 'created_at') => $since($query, $created)
            ->selectRaw("{$symbol} as symbol, SUM({$amount}) as amount, COUNT(*) as count")
            ->groupBy($symbol)
            ->get()
            ->map(fn ($r) => ['symbol' => $r->symbol, 'amount' => $r->amount, 'count' => $r->count]);

        $fees = fn (array $subtypes, bool $exchangeUser) => $grouped(
            Transaction::query()
                ->join('wallets', 'wallets.id', '=', 'transactions.wallet_id')
                ->where('transactions.type', TransactionTypeEnum::FEE)
                ->whereIn('transactions.subtype', $subtypes)
                ->where('transactions.user_id', $exchangeUser ? '=' : '!=', $this->exchangeUserId),
            'wallets.currency_symbol',
            'ABS(transactions.amount)',
            'transactions.created_at'
        );

        return match ($type) {
            'withdrawals' => $grouped(
                Withdrawal::query()->where('status', WithdrawalStatusEnum::COMPLETED)->where('user_id', '!=', $this->exchangeUserId),
                'currency_symbol', 'amount'
            ),
            'deposits' => $grouped(
                Deposit::query()->where('status', DepositStatusEnum::CONFIRMED)->where('user_id', '!=', $this->exchangeUserId),
                'currency_symbol', 'amount'
            ),
            'otc_fees' => $fees([TransactionSubTypeEnum::OTC], true),
            'spot_fees' => $fees([TransactionSubTypeEnum::SPOT], false),
            'withdrawal_fees' => $fees([TransactionSubTypeEnum::EXCHANGE_WITHDRAWAL_FEE], true),
            'ref_withdrawals' => $grouped(ExchangeAssetsWithdrawal::query(), 'currency_symbol', 'amount'),
            // The USDT actually paid/received is the filled value in the exchange response.
            'ref_buys', 'ref_sells' => $since(ExchangeTransaction::query()->where('side', $type === 'ref_buys' ? 'buy' : 'sell'))
                ->get(['currency_symbol', 'amount', 'response'])
                ->groupBy('currency_symbol')
                ->map(fn (Collection $txs, $symbol) => [
                    'symbol' => $symbol,
                    'amount' => $txs->sum(fn ($t) => (float) $t->amount),
                    'count' => $txs->count(),
                    'usdt' => $txs->sum(fn ($t) => (float) ($t->response_data['filled_value'] ?? 0)),
                ])
                ->values(),
        };
    }

    /** Fee transactions that are exchange income, joined with their wallet. */
    private function revenueQuery()
    {
        return Transaction::query()
            ->join('wallets', 'wallets.id', '=', 'transactions.wallet_id')
            ->where('transactions.type', TransactionTypeEnum::FEE)
            ->where(function ($q) {
                // Spot fees are recorded on the paying user's wallet; the others are credited to the exchange wallet.
                $q->where(fn ($q) => $q
                    ->where('transactions.subtype', TransactionSubTypeEnum::SPOT)
                    ->where('transactions.user_id', '!=', $this->exchangeUserId))
                    ->orWhere(fn ($q) => $q
                        ->whereIn('transactions.subtype', [
                            TransactionSubTypeEnum::OTC,
                            TransactionSubTypeEnum::EXCHANGE_WITHDRAWAL_FEE,
                            TransactionSubTypeEnum::STOCK,
                        ])
                        ->where('transactions.user_id', $this->exchangeUserId));
            });
    }

    /** The exchange's own user and the users assigned to the spot trading bot: their wallets are not customer funds. */
    private function nonCustomerUserIds(): array
    {
        return SpotBotSetting::query()
            ->whereNotNull('fake_user_id')
            ->distinct()
            ->pluck('fake_user_id')
            ->push($this->exchangeUserId)
            ->unique()
            ->values()
            ->all();
    }

    /** USDT volume per day for spot trades / OTC orders. */
    private function dailyVolume($query, Collection $days): array
    {
        $prices = $this->prices();
        $markets = $this->markets();
        $volume = $days->mapWithKeys(fn ($d) => [$d['date'] => 0.0])->all();

        $rows = $query->where('created_at', '>=', Carbon::parse($days->first()['date'])->startOfDay())
            ->selectRaw('market_id, DATE(created_at) as day, SUM(quantity * price) as volume')
            ->groupByRaw('market_id, DATE(created_at)')
            ->get();

        foreach ($rows as $row) {
            $quote = $markets[$row->market_id]['quote'] ?? null;
            $volume[$row->day] = ($volume[$row->day] ?? 0) + (float) $row->volume * ($prices[$quote] ?? 1);
        }

        return $volume;
    }

    /** USDT value per day of user deposits / withdrawals (exchange user excluded). */
    private function dailyFlow($query, Collection $days): Collection
    {
        $prices = $this->prices();
        $values = $days->mapWithKeys(fn ($d) => [$d['date'] => 0.0])->all();

        $rows = $query->where('user_id', '!=', $this->exchangeUserId)
            ->where('created_at', '>=', Carbon::parse($days->first()['date'])->startOfDay())
            ->selectRaw('currency_symbol, DATE(created_at) as day, SUM(amount) as amount')
            ->groupByRaw('currency_symbol, DATE(created_at)')
            ->get();

        foreach ($rows as $row) {
            $values[$row->day] = ($values[$row->day] ?? 0) + (float) $row->amount * ($prices[$row->currency_symbol] ?? 0);
        }

        return collect($values)->map(fn ($v) => round($v, 2))->values();
    }

    private function topPairs($query): Collection
    {
        $prices = $this->prices();
        $markets = $this->markets();
        $logos = $this->logos();

        $pairs = $query->selectRaw('market_id, COUNT(*) as trades, SUM(quantity * price) as volume')
            ->groupBy('market_id')
            ->get()
            ->map(function ($row) use ($markets, $prices, $logos) {
                $market = $markets[$row->market_id] ?? null;
                if (! $market) {
                    return null;
                }

                return [
                    'pair' => $market['base'] . '/' . $market['quote'],
                    'base' => $market['base'],
                    'logo' => $logos[$market['base']] ?? Currency::logoUrl(null),
                    'trades' => (int) $row->trades,
                    'volume' => round((float) $row->volume * ($prices[$market['quote']] ?? 1), 2),
                ];
            })
            ->filter()
            ->sortByDesc('volume')
            ->take(5)
            ->values();

        $max = $pairs->max('volume') ?: 1;

        return $pairs->map(fn ($p) => $p + ['share' => round($p['volume'] / $max * 100, 1)]);
    }

    /** symbol => USDT price, computed once per minute instead of per row. */
    private function prices(): array
    {
        return Cache::remember('dashboard:prices', self::CACHE_TTL, fn () => Currency::query()
            ->with('baseMarket.activeExchangePrice')
            ->get()
            ->mapWithKeys(fn (Currency $c) => [$c->symbol => (float) $c->exchange_price])
            ->all());
    }

    private function logos(): array
    {
        return Cache::remember('dashboard:logos', self::CACHE_TTL, fn () => Currency::query()
            ->get(['symbol', 'logo'])
            ->mapWithKeys(fn (Currency $c) => [$c->symbol => $c->coinLogo()])
            ->all());
    }

    /** market id => [base, quote] */
    private function markets(): array
    {
        return Cache::remember('dashboard:markets', self::CACHE_TTL, fn () => Market::query()
            ->get(['id', 'base_currency', 'quote_currency'])
            ->mapWithKeys(fn (Market $m) => [$m->id => ['base' => $m->base_currency, 'quote' => $m->quote_currency]])
            ->all());
    }

    /** The last $count days, oldest first, with a Jalali label. */
    private function days(int $count): Collection
    {
        return collect(range($count - 1, 0))->map(function (int $ago) {
            $date = now()->subDays($ago);

            return [
                'date' => $date->toDateString(),
                'label' => jdate($date->toDateString())->format('d M'),
            ];
        });
    }

    private function change(float $current, float $previous): ?float
    {
        return $previous > 0 ? round(($current - $previous) / $previous * 100, 1) : null;
    }
}
