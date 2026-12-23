<?php

namespace App\Http\Controllers\Admin\Bot;

use App\Helpers\DateFormatter;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Bot\BotBuyAttempt;
use App\Models\Bot\BotBuyExecution;
use App\Models\Bot\BotOrder;
use App\Models\Bot\BotSellOrder;
use App\Models\Bot\BotTradeSettlement;
use App\Models\Bot\BotAutoTradeEvent;
use App\Models\Bot\BotUserSettings;
use App\Models\Bot\BotWallet;
use App\Models\Bot\BotWalletTransfer;
use App\Models\Currency;
use App\Models\User;
use App\Services\Bot\BotAdminApiClient;
use App\Services\Bot\BotAutoTradeToggleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class BotOrderController extends Controller
{
    public function __construct(
        private readonly BotAdminApiClient $botApi,
        private readonly BotAutoTradeToggleService $toggle,
    ) {
    }

    /**
     * Landing page: one row per user who has placed at least one bot order,
     * with a quick aggregate of their activity and user/coin search filters.
     */
    public function index(Request $request): View
    {
        $userId = $request->filled('user') ? (int) $request->get('user') : null;
        $currencyId = $request->filled('currency_id') ? (int) $request->get('currency_id') : null;

        $sortable = [
            'orders_count'     => 'orders_count',
            'invested_balance' => 'invested_balance',
            'locked_balance'   => 'locked_balance',
            'free_balance'     => 'free_balance',
            'profit_balance'   => 'profit_balance',
            'auto_trade'       => 'auto_trade_enabled',
            'last_order_at'    => 'last_order_at',
        ];
        $sort = array_key_exists($request->get('sort'), $sortable)
            ? $request->get('sort')
            : 'last_order_at';
        $dir = strtolower((string) $request->get('dir')) === 'asc' ? 'asc' : 'desc';

        $currencies = Currency::query()
            ->orderBy('symbol')
            ->get(['id', 'name', 'symbol', 'logo']);

        // Same figure as the free-balance column: unlocked bot-wallet USDT, floored at zero.
        $freeBalanceSql = 'CASE WHEN (COALESCE(MAX(bot_wallets.balance), 0) - COALESCE(MAX(bot_wallets.locked_balance), 0)) > 0 THEN (COALESCE(MAX(bot_wallets.balance), 0) - COALESCE(MAX(bot_wallets.locked_balance), 0)) ELSE 0 END';

        $rows = BotOrder::query()
            ->join('users', 'users.id', '=', 'bot_orders.user_id')
            ->leftJoin('bot_wallets', 'bot_wallets.user_id', '=', 'users.id')
            ->leftJoin('bot_user_settings', 'bot_user_settings.user_id', '=', 'users.id')
            ->selectRaw('users.id as user_id, users.email, users.mobile, users.username')
            ->selectRaw('COUNT(bot_orders.id) as orders_count')
            ->selectRaw('COALESCE(MAX(bot_wallets.balance), 0) as invested_balance')
            ->selectRaw('MAX(bot_orders.created_at) as last_order_at')
            ->selectRaw('COALESCE(MAX(bot_wallets.locked_balance), 0) as locked_balance')
            ->selectRaw('COALESCE(MAX(bot_wallets.profit_balance), 0) as profit_balance')
            ->selectRaw($freeBalanceSql . ' as free_balance')
            ->selectRaw('COALESCE(MAX(bot_user_settings.auto_trade_enabled), 0) as auto_trade_enabled')
            ->when($currencyId, function ($q) use ($currencyId) {
                $q->whereIn('users.id', function ($sub) use ($currencyId) {
                    $sub->select('bot_orders.user_id')
                        ->from('bot_orders')
                        ->join('bot_buy_executions', 'bot_buy_executions.bot_order_id', '=', 'bot_orders.id')
                        ->where('bot_buy_executions.currency_id', $currencyId);
                });
            })
            ->when($userId, fn ($q) => $q->where('users.id', $userId))
            ->groupBy('users.id', 'users.email', 'users.mobile', 'users.username')
            ->orderBy($sortable[$sort], $dir)
            ->when($sort !== 'last_order_at', fn ($q) => $q->orderByDesc('last_order_at'))
            ->paginate(20)
            ->withQueryString();

        // Unlocked bot-wallet USDT, one row per user. The order join multiplies
        // rows, so free balance is computed after GROUP BY (see $freeBalanceSql).
        $freeByUserWithOrders = DB::query()
            ->fromSub(
                BotOrder::query()
                    ->join('users', 'users.id', '=', 'bot_orders.user_id')
                    ->leftJoin('bot_wallets', 'bot_wallets.user_id', '=', 'users.id')
                    ->groupBy('users.id')
                    ->selectRaw('users.id as user_id')
                    ->selectRaw($freeBalanceSql . ' as free_balance'),
                'user_free_balances'
            )
            ->selectRaw('COALESCE(SUM(free_balance), 0) as total')
            ->selectRaw('COALESCE(SUM(CASE WHEN free_balance > 0 THEN 1 ELSE 0 END), 0) as users')
            ->first();

        // Wallets with no bot_orders row never reach the table or the card above.
        // One wallet per user (unique), so no GROUP BY is required.
        $walletFreeSql = 'CASE WHEN (COALESCE(balance, 0) - COALESCE(locked_balance, 0)) > 0 THEN (COALESCE(balance, 0) - COALESCE(locked_balance, 0)) ELSE 0 END';
        $freeWithoutOrders = DB::table('bot_wallets')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('bot_orders')
                    ->whereColumn('bot_orders.user_id', 'bot_wallets.user_id');
            })
            ->selectRaw('COALESCE(SUM(' . $walletFreeSql . '), 0) as total')
            ->selectRaw('COALESCE(SUM(CASE WHEN (COALESCE(balance, 0) - COALESCE(locked_balance, 0)) > 0 THEN 1 ELSE 0 END), 0) as users')
            ->first();

        // Independent of the current page and search filters.
        $totalFreeBalance = $freeByUserWithOrders->total;
        $freeBalanceWithOrdersUsers = (int) $freeByUserWithOrders->users;
        $freeBalanceWithoutOrders = $freeWithoutOrders->total;
        $freeBalanceWithoutOrdersUsers = (int) $freeWithoutOrders->users;
        $totalFreeBalanceAll = bcadd((string) $totalFreeBalance, (string) $freeBalanceWithoutOrders, 8);
        $freeBalanceAllUsers = $freeBalanceWithOrdersUsers + $freeBalanceWithoutOrdersUsers;

        return view('dashboard.bot.orders.index', compact(
            'rows',
            'sort',
            'dir',
            'currencies',
            'totalFreeBalance',
            'freeBalanceWithOrdersUsers',
            'freeBalanceWithoutOrders',
            'freeBalanceWithoutOrdersUsers',
            'totalFreeBalanceAll',
            'freeBalanceAllUsers',
        ));
    }

    /**
     * Per-user overview: a full capital/PnL summary aggregated across ALL of the
     * user's bot orders, plus an auto-trade toggle and the user's order list.
     */
    public function userShow(Request $request, User $user): View
    {
        $wallet   = BotWallet::firstOrNew(['user_id' => $user->id]);
        $settings = BotUserSettings::firstOrNew(['user_id' => $user->id]);
        $currencyId = $request->filled('currency_id') ? (int) $request->get('currency_id') : null;

        // ── Current real-money state (authoritative, from the bot wallet) ──────
        // `balance` already represents the user's total capital in the bot — it is
        // only ever adjusted by realized net_pnl (see SettlementService::updateWallet),
        // while `locked_balance` is just the portion of `balance` currently tied up
        // in open positions. So `balance` alone (NOT balance + locked) is the actual
        // invested capital; adding locked on top would double-count it.
        $balance   = (float) $wallet->balance;
        $locked    = (float) $wallet->locked_balance;
        $withdrawable = max(0, $balance - $locked);
        $actualInvestment = $balance;
        $realizedProfit   = (float) $wallet->profit_balance;

        // ── Locked-balance breakdown (for the card popover) ────────────────
        // At buy time the FULL allocated_usdt is locked, but settlements only
        // release cost_basis (amount × avg_buy_price). When the reference
        // exchange charged the buy fee in the BASE coin, filled_amount is
        // recorded net of that fee, so cost_basis = allocated − fee and the
        // fee-equivalent stays behind in locked_balance. Split the current
        // locked into "backing open sell tiers" vs that residual.
        $lockedOpenCost = (float) BotSellOrder::query()
            ->join('bot_buy_executions', 'bot_buy_executions.id', '=', 'bot_sell_orders.bot_buy_execution_id')
            ->join('bot_orders', 'bot_orders.id', '=', 'bot_buy_executions.bot_order_id')
            ->where('bot_orders.user_id', $user->id)
            ->where('bot_sell_orders.status', 'OPEN')
            ->selectRaw('COALESCE(SUM(bot_sell_orders.amount_to_sell * bot_buy_executions.avg_buy_price),0) as v')
            ->value('v');
        $lockedResidual = max(0, $locked - $lockedOpenCost);

        // Buy fees the reference exchange charged in the base coin (stored in
        // USDT terms) — the source of the residual above.
        $baseFeeBuys = BotBuyExecution::query()
            ->join('bot_orders', 'bot_orders.id', '=', 'bot_buy_executions.bot_order_id')
            ->where('bot_orders.user_id', $user->id)
            ->where('bot_buy_executions.buy_ref_exchange_fee', '>', 0)
            ->whereNotNull('bot_buy_executions.buy_ref_exchange_fee_currency')
            ->whereRaw("UPPER(bot_buy_executions.buy_ref_exchange_fee_currency) <> 'USDT'")
            ->selectRaw('UPPER(bot_buy_executions.buy_ref_exchange_fee_currency) as fee_currency')
            ->selectRaw('SUM(bot_buy_executions.buy_ref_exchange_fee) as fee_usdt')
            ->groupByRaw('UPPER(bot_buy_executions.buy_ref_exchange_fee_currency)')
            ->get();

        // ── Lifetime realized figures (from settlements) ──────────────────────
        $pnl = BotTradeSettlement::where('user_id', $user->id)
            ->selectRaw('COALESCE(SUM(net_pnl),0) as net_pnl')
            ->selectRaw('COALESCE(SUM(cost_basis),0) as freed')
            ->selectRaw('COALESCE(SUM(gross_revenue),0) as gross_revenue')
            ->selectRaw('COALESCE(SUM(exchange_fee),0) as settled_exchange_fee')
            ->selectRaw('COALESCE(SUM(CASE WHEN net_pnl > 0 THEN net_pnl ELSE 0 END),0) as positive_pnl')
            ->selectRaw('COALESCE(SUM(CASE WHEN net_pnl < 0 THEN net_pnl ELSE 0 END),0) as negative_pnl')
            ->selectRaw('COALESCE(SUM(network_fee),0) as network_fee')
            ->selectRaw('COALESCE(SUM(performance_fee),0) as performance_fee')
            ->selectRaw('COALESCE(SUM(cancel_fee),0) as cancel_fee')
            ->first();

        $totalPnl    = (float) $pnl->net_pnl;
        $freedUsdt   = (float) $pnl->freed;
        $positivePnl = (float) $pnl->positive_pnl;
        $negativePnl = abs((float) $pnl->negative_pnl);

        // P&L breakdown for the card popover: net_pnl is exactly
        // price-pnl − (network + exchange + performance + cancel),
        // all summed from the same settlement rows.
        $grossRevenue       = (float) $pnl->gross_revenue;
        $settledExchangeFee = (float) $pnl->settled_exchange_fee;
        $pricePnl           = $grossRevenue - $freedUsdt;

        $networkFee     = (float) $pnl->network_fee;
        $performanceFee = (float) $pnl->performance_fee;
        $cancelFee      = (float) $pnl->cancel_fee;

        // Ref-exchange fee is charged the moment a buy/sell fills on the reference
        // exchange (CoinEx) — it must NOT be read from bot_trade_settlements, since a
        // settlement row for a buy only exists once its sell side later fills/cancels.
        // An open (unsold) position would otherwise show 0 fee despite having already
        // paid a buy-side fee. Sum directly from the source columns instead.
        $buyRefExchangeFee = (float) BotBuyExecution::query()
            ->join('bot_orders', 'bot_orders.id', '=', 'bot_buy_executions.bot_order_id')
            ->where('bot_orders.user_id', $user->id)
            ->where('bot_buy_executions.status', '!=', 'SKIPPED')
            ->sum('bot_buy_executions.buy_ref_exchange_fee');

        $sellRefExchangeFee = (float) BotSellOrder::query()
            ->join('bot_buy_executions', 'bot_buy_executions.id', '=', 'bot_sell_orders.bot_buy_execution_id')
            ->join('bot_orders', 'bot_orders.id', '=', 'bot_buy_executions.bot_order_id')
            ->where('bot_orders.user_id', $user->id)
            ->sum('bot_sell_orders.sell_ref_exchange_fee');

        $refExchangeFee = $buyRefExchangeFee + $sellRefExchangeFee;

        // Transfer fees are read from the dedicated bot_wallet_transfers ledger
        // (one row per transferIn/transferOut call), keyed by direction.
        $depositTransferFee = (float) BotWalletTransfer::where('user_id', $user->id)
            ->where('direction', BotWalletTransfer::DIRECTION_IN)
            ->sum('fee');
        $withdrawTransferFee = (float) BotWalletTransfer::where('user_id', $user->id)
            ->where('direction', BotWalletTransfer::DIRECTION_OUT)
            ->sum('fee');

        $tradeFees    = $networkFee + $refExchangeFee + $performanceFee + $cancelFee;
        $transferFees = $depositTransferFee + $withdrawTransferFee;
        $totalFees    = $tradeFees + $transferFees;

        // Exchange revenue card is explicitly "deposit fee + performance fee".
        $platformRevenue = $performanceFee + $depositTransferFee;

        // Gross allocated across all non-skipped executions. This intentionally
        // double-counts reinvested principal — it is the "how much was ever
        // deployed" figure the actual-investment card corrects against.
        $grossAllocated = (float) BotBuyExecution::query()
            ->join('bot_orders', 'bot_orders.id', '=', 'bot_buy_executions.bot_order_id')
            ->where('bot_orders.user_id', $user->id)
            ->where('bot_buy_executions.status', '!=', 'SKIPPED')
            ->sum('bot_buy_executions.allocated_usdt');

        // Sum of every order's requested amount — the figure that used to be the
        // "total allocation" column of the orders list. It differs from
        // $grossAllocated whenever an order was not fully executed.
        $ordersTotalAmount = (float) BotOrder::query()
            ->where('user_id', $user->id)
            ->sum('total_amount_usdt');

        // ── Wallet flows (from the bot_wallet_transfers ledger) ─────────────────
        $deposits = (float) BotWalletTransfer::where('user_id', $user->id)
            ->where('direction', BotWalletTransfer::DIRECTION_IN)
            ->sum('gross_amount');
        $withdrawals = (float) BotWalletTransfer::where('user_id', $user->id)
            ->where('direction', BotWalletTransfer::DIRECTION_OUT)
            ->sum('gross_amount');

        // ── Capital allocation chart percentages ───────────────────────────────
        // withdrawable = actualInvestment - locked by definition, so these always
        // sum to exactly 100% (a real utilization split, not an approximation).
        $lockedPct = $actualInvestment > 0 ? min(100, ($locked / $actualInvestment) * 100) : 0;
        $freePct   = $actualInvestment > 0 ? max(0, 100 - $lockedPct) : 0;

        // ── Referral: who introduced this user + how much they've earned from them ──
        $user->loadMissing('introducerReferral.user');
        $introducer = $user->introducerReferral?->user;
        $referralPaid = (float) BotTradeSettlement::where('user_id', $user->id)->sum('referral_fee');

        $currencies = Currency::query()
            ->orderBy('symbol')
            ->get(['id', 'name', 'symbol', 'logo']);

        $orders = BotOrder::where('user_id', $user->id)
            ->when($currencyId, function ($q) use ($currencyId) {
                $q->whereExists(function ($sub) use ($currencyId) {
                    $sub->selectRaw('1')
                        ->from('bot_buy_executions')
                        ->whereColumn('bot_buy_executions.bot_order_id', 'bot_orders.id')
                        ->where('bot_buy_executions.currency_id', $currencyId);
                });
            })
            ->latest('created_at')
            ->paginate(15)
            ->withQueryString();

        $orderIds = $orders->getCollection()->pluck('id');
        $orderPnl = $orderIds->isEmpty()
            ? collect()
            : BotTradeSettlement::query()
                ->join('bot_buy_executions', 'bot_buy_executions.id', '=', 'bot_trade_settlements.bot_buy_execution_id')
                ->whereIn('bot_buy_executions.bot_order_id', $orderIds)
                ->groupBy('bot_buy_executions.bot_order_id')
                ->selectRaw('bot_buy_executions.bot_order_id')
                ->selectRaw('COALESCE(SUM(bot_trade_settlements.net_pnl), 0) as net_pnl')
                ->get()
                ->keyBy('bot_order_id');

        $lastChange  = BotAutoTradeEvent::where('user_id', $user->id)->latest('id')->first();
        $lastDisable = BotAutoTradeEvent::where('user_id', $user->id)
            ->where('enabled', false)
            ->latest('id')
            ->first();

        return view('dashboard.bot.orders.user', compact(
            'user', 'settings', 'orders', 'orderPnl', 'currencies',
            'balance', 'locked', 'withdrawable', 'actualInvestment', 'realizedProfit',
            'totalPnl', 'freedUsdt', 'positivePnl', 'negativePnl', 'grossAllocated',
            'ordersTotalAmount',
            'deposits', 'withdrawals', 'lockedPct', 'freePct',
            'tradeFees', 'transferFees', 'totalFees',
            'depositTransferFee', 'withdrawTransferFee', 'refExchangeFee',
            'networkFee', 'performanceFee', 'cancelFee',
            'platformRevenue', 'introducer', 'referralPaid',
            'grossRevenue', 'settledExchangeFee', 'pricePnl',
            'lockedOpenCost', 'lockedResidual', 'baseFeeBuys',
            'lastChange', 'lastDisable'
        ));
    }

    /**
     * Enable/disable the bot (auto-trade) for a user from the admin panel.
     * Only flips the shared DB flag; the api-service reacts to it on its side.
     */
    public function toggleAutoTrade(User $user): JsonResponse
    {
        $admin = auth('admin')->user();
        if (! $admin instanceof Admin) {
            abort(401);
        }

        $settings = BotUserSettings::firstOrCreate(
            ['user_id' => $user->id],
            ['auto_trade_enabled' => false, 'reinvest_enabled' => false],
        );

        $enabled = ! (bool) $settings->auto_trade_enabled;
        $this->toggle->setByAdmin($user, $enabled, $admin);

        $settings->refresh();

        $lastChange  = BotAutoTradeEvent::where('user_id', $user->id)->latest('id')->first();
        $lastDisable = BotAutoTradeEvent::where('user_id', $user->id)
            ->where('enabled', false)
            ->latest('id')
            ->first();

        return response()->json([
            'enabled'      => (bool) $settings->auto_trade_enabled,
            'message'      => $settings->auto_trade_enabled
                ? 'ربات برای این کاربر روشن شد.'
                : 'ربات برای این کاربر خاموش شد.',
            'last_change'  => $lastChange?->toAdminArray(),
            'last_disable' => $lastDisable?->toAdminArray(),
        ]);
    }

    public function show(BotOrder $botOrder): View
    {
        $botOrder->load([
            'user.introducerReferral.user',
            'buyExecutions.currency',
            'buyExecutions.sellOrders.settlement',
            'buyExecutions.sellOrders.currencyCancellation',
        ]);

        $settlements = \App\Models\Bot\BotTradeSettlement::query()
            ->whereIn('bot_buy_execution_id', $botOrder->buyExecutions->pluck('id'))
            ->with(['sellOrder', 'buyExecution.currency'])
            ->orderBy('settled_at')
            ->get();

        $symbols = $botOrder->buyExecutions->pluck('currency.symbol')->filter()->unique()->values()->all();
        $markets = \App\Models\Market::whereIn('base_currency', $symbols)
            ->where('quote_currency', 'USDT')
            ->get(['id', 'base_currency'])
            ->keyBy('base_currency');

        // ── Capital summary stats ─────────────────────────────────────────
        $totalInvested = (float) $botOrder->total_amount_usdt;

        // Freed: sum of cost_basis released from locked_balance across all settled positions.
        // cost_basis is populated on every settlement type (fills and cancels), so no filter needed.
        $freedUsdt = $settlements->sum(fn ($s) => (float) $s->cost_basis);

        // Locked: proportional allocated_usdt still sitting in OPEN sell orders
        $lockedUsdt = 0.0;
        foreach ($botOrder->buyExecutions as $exec) {
            if ($exec->status !== 'BOUGHT') {
                continue;
            }
            $openSharePct = $exec->sellOrders->where('status', 'OPEN')->sum('share_percent');
            $lockedUsdt += (float) $exec->allocated_usdt * ((float) $openSharePct / 100);
        }

        $totalPnl    = $settlements->sum(fn ($s) => (float) $s->net_pnl);
        $positivePnl = $settlements->filter(fn ($s) => (float) $s->net_pnl > 0)->sum(fn ($s) => (float) $s->net_pnl);
        $negativePnl = abs($settlements->filter(fn ($s) => (float) $s->net_pnl < 0)->sum(fn ($s) => (float) $s->net_pnl));

        $freedPct  = $totalInvested > 0 ? min(100, ($freedUsdt / $totalInvested) * 100) : 0;
        $lockedPct = $totalInvested > 0 ? min(100 - $freedPct, ($lockedUsdt / $totalInvested) * 100) : 0;

        // ── Referral paid to this user's introducer for this order ──────────────
        $introducer   = $botOrder->user?->introducerReferral?->user;
        $referralPaid = $settlements->sum(fn ($s) => (float) $s->referral_fee);

        return view('dashboard.bot.orders.show', compact(
            'botOrder', 'settlements', 'markets',
            'totalInvested', 'freedUsdt', 'lockedUsdt',
            'totalPnl', 'positivePnl', 'negativePnl',
            'freedPct', 'lockedPct', 'introducer', 'referralPaid'
        ));
    }

    public function updateDescription(Request $request, BotOrder $botOrder): JsonResponse
    {
        $data = $request->validate([
            'admin_description' => 'nullable|string|max:10000',
        ]);

        $botOrder->update([
            'admin_description' => isset($data['admin_description']) && trim($data['admin_description']) !== ''
                ? trim($data['admin_description'])
                : null,
        ]);

        return response()->json([
            'ok'                => true,
            'admin_description' => $botOrder->admin_description,
            'message'           => 'یادداشت ادمین ذخیره شد.',
        ]);
    }

    /* ── Cancel operations (proxied to api-service, where the reference-exchange
       adapter lives). All real work — canceling limit sells on the reference
       exchange and market-selling the freed coin — happens there. ── */

    public function cancelPreview(BotOrder $botOrder): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->cancelOrderPreview($botOrder->id));
    }

    public function cancel(BotOrder $botOrder): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->cancelOrder($botOrder->id));
    }

    public function cancelAllPreview(User $user): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->cancelAllPreview($user->id));
    }

    public function cancelAll(User $user): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->cancelAll($user->id));
    }

    public function currencyCancelPreview(Currency $currency): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->currencyCancelPreview($currency->id));
    }

    public function currencyCancel(Request $request, Currency $currency): JsonResponse
    {
        $data = $request->validate([
            'cancel_on_exchange' => ['required', 'boolean'],
            'sell_on_exchange'   => ['required', 'boolean'],
            'pay_profit'         => ['required', 'boolean'],
            'deduct_loss'        => ['required', 'boolean'],
            'reason'             => ['required', 'string', 'min:3', 'max:2000'],
        ], [
            'reason.required' => 'نوشتن دلیل لغو الزامی است.',
            'reason.min'      => 'دلیل لغو باید حداقل ۳ کاراکتر باشد.',
        ]);

        return $this->forwardBotApi(fn () => $this->botApi->currencyCancel($currency->id, [
            'cancel_on_exchange' => (bool) $data['cancel_on_exchange'],
            'sell_on_exchange'   => (bool) $data['sell_on_exchange'],
            'pay_profit'         => (bool) $data['pay_profit'],
            'deduct_loss'        => (bool) $data['deduct_loss'],
            'reason'             => trim($data['reason']),
        ]));
    }

    /* ── Re-place a coin's CoinEx sell tiers on Binance (BotSellMigrationController page). ── */

    public function sellMigrationPreview(Currency $currency): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->sellMigrationPreview($currency->id), 'sell_migration');
    }

    public function sellMigrationStart(Currency $currency): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->sellMigrationStart($currency->id), 'sell_migration');
    }

    /* ── Sell tiers waiting for Binance's price ceiling (BotWaitingSellsController page). ── */

    public function waitingSellsDetails(Currency $currency): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->waitingSellsDetails($currency->id), 'waiting_sells');
    }

    public function waitingSellsPlaceCurrency(Currency $currency): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->waitingSellsPlaceCurrency($currency->id), 'waiting_sells');
    }

    public function waitingSellsTrimCurrency(Currency $currency): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->waitingSellsTrimCurrency($currency->id), 'waiting_sells');
    }

    public function waitingSellsPlaceTier(BotSellOrder $sellOrder): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->waitingSellsPlaceTier($sellOrder->id), 'waiting_sells');
    }

    /* ── Admin-triggered buy from the user's free bot balance. Sizing, gating
       and the wallet lock all live in api-service's BotBuyOrchestrator; the
       panel only previews and confirms. ── */

    public function buyPreview(User $user): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->buyPreview($user->id), 'buy');
    }

    public function buy(User $user): JsonResponse
    {
        return $this->forwardBotApi(fn () => $this->botApi->buy($user->id), 'buy');
    }

    /**
     * Why the user's free balance did (or did not) enter a buy cycle.
     *
     * Reads bot_buy_attempts straight from the shared DB — api-service writes a
     * row on every orchestrator run, so no proxy call is needed. Paired with the
     * settlement timeline so a stranded balance can be traced to the sell fill
     * that freed it.
     */
    public function buyAttempts(User $user): JsonResponse
    {
        $attempts = BotBuyAttempt::where('user_id', $user->id)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (BotBuyAttempt $a) => $a->toAdminArray())
            ->all();

        $settlements = BotTradeSettlement::query()
            ->join('bot_buy_executions', 'bot_buy_executions.id', '=', 'bot_trade_settlements.bot_buy_execution_id')
            ->leftJoin('currencies', 'currencies.id', '=', 'bot_buy_executions.currency_id')
            ->where('bot_trade_settlements.user_id', $user->id)
            ->orderByDesc('bot_trade_settlements.settled_at')
            ->limit(50)
            ->get([
                'bot_trade_settlements.id',
                'bot_trade_settlements.bot_sell_order_id',
                'bot_trade_settlements.cost_basis',
                'bot_trade_settlements.net_pnl',
                'bot_trade_settlements.settled_at',
                'currencies.symbol as currency_symbol',
            ])
            ->map(fn ($s) => [
                'id'                => (int) $s->id,
                'bot_sell_order_id' => (int) $s->bot_sell_order_id,
                'currency_symbol'   => strtoupper((string) $s->currency_symbol),
                'freed_usdt'        => (string) $s->cost_basis,
                'net_pnl'           => (string) $s->net_pnl,
                'at_display'        => DateFormatter::convertToPersianDate($s->settled_at, 'H:i:s %Y/%m/%d'),
            ])
            ->all();

        return response()->json([
            'ok'          => true,
            'attempts'    => $attempts,
            'settlements' => $settlements,
        ]);
    }

    private function forwardBotApi(\Closure $call, string $logKey = 'cancel'): JsonResponse
    {
        $context = [
            'api_url' => (string) config('smart-bot.api_url'),
            'path'    => request()->path(),
            'method'  => request()->method(),
            'admin_id'=> auth()->id(),
        ];

        try {
            $response = $call();
        } catch (\Throwable $e) {
            Log::error("bot.{$logKey}.forward_exception", $context + [
                'exception' => $e::class,
                'message'   => $e->getMessage(),
                'file'      => $e->getFile().':'.$e->getLine(),
            ]);

            return response()->json([
                'ok'    => false,
                'error' => 'ارتباط با سرویس API برقرار نشد: ' . $e->getMessage(),
            ], 502);
        }

        $status  = $response->status();
        $rawBody = (string) $response->body();
        $payload = $response->json();

        if ($payload === null || ($payload['ok'] ?? true) === false || $status >= 400) {
            Log::warning("bot.{$logKey}.forward_bad_response", $context + [
                'http_status' => $status,
                'ok_flag'     => $payload['ok'] ?? null,
                'error'       => $payload['error'] ?? null,
                'body_snip'   => mb_substr($rawBody, 0, 2000),
            ]);
        } else {
            Log::info("bot.{$logKey}.forward_ok", $context + [
                'http_status' => $status,
                'mode'        => $payload['mode'] ?? null,
                'orders'      => isset($payload['orders']) ? count($payload['orders']) : null,
            ]);
        }

        if ($payload === null) {
            return response()->json([
                'ok'    => false,
                'error' => 'پاسخ نامعتبر از سرویس API.',
                'body'  => $rawBody,
            ], $status ?: 502);
        }

        return response()->json($payload, $status);
    }
}
