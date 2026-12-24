<?php

use App\Models\Bot\BotBuyExecution;
use App\Models\Exchange;
use App\Models\Bot\BotCurrencyCancellation;
use App\Models\Bot\BotGlobalSettings;
use App\Models\Bot\BotOrder;
use App\Models\Bot\BotSellOrder;
use App\Models\Bot\BotSignal;
use App\Models\Bot\BotTradeSettlement;
use App\Models\Bot\BotWallet;
use App\Models\Currency;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Bot\BotCurrencyCancelService;
use App\Services\Bot\ReferenceExchange\ExchangeContract;
use App\Services\Bot\ReferenceExchange\ExchangeOrderResult;
use App\Services\Bot\ReferenceExchange\ExchangeOrderStatus;
use App\Services\Bot\SettlementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeExchange;

uses(RefreshDatabase::class);

beforeEach(function () {
    // transactions.coin_price exists in the real schema but no migration creates it.
    if (! Schema::hasColumn('transactions', 'coin_price')) {
        Schema::table('transactions', fn (Blueprint $t) => $t->decimal('coin_price', 30, 8)->nullable());
    }

    $exchangeUser = User::factory()->create();
    config(['bitexroom.user_id' => $exchangeUser->id]);
    Wallet::create([
        'user_id'         => $exchangeUser->id,
        'currency_symbol' => 'USDT',
        'balance'         => '0',
        'locked_balance'  => '0',
    ]);

    BotGlobalSettings::create([
        'min_deposit_usdt'          => 20,
        'alpha_weight'              => 0.15,
        'default_sell_orders_count' => 3,
        'performance_fee_percent'   => 20,
        'p2p_min_order_value'       => 5,
        'transfer_fee_tiers'        => [],
        'is_enabled'                => true,
    ]);

    $this->fake = new FakeExchange();
    $this->app->instance(ExchangeContract::class, $this->fake);
});

function ccCurrency(string $symbol): Currency
{
    return Currency::forceCreate(['name' => $symbol, 'persian_name' => $symbol, 'symbol' => $symbol]);
}

function ccSignal(Currency $currency): BotSignal
{
    return BotSignal::create([
        'currency_id'            => $currency->id,
        'priority'               => 1,
        'floor_price'            => '0',
        'ceiling_price'          => '1000000',
        'min_buy_amount_usdt'    => '5',
        'max_allocation_percent' => '100',
        'sell_orders_count'      => 1,
        'sell_mode'              => 'EQUAL',
        'sell_targets'           => [],
        'is_active'              => true,
    ]);
}

/**
 * One user's order holding $amount of $currency bought at $avg, all in a single
 * OPEN tier. Wallet: balance 100, locked = allocated.
 *
 * @return array{user:User, order:BotOrder, execution:BotBuyExecution, sell:BotSellOrder}
 */
function ccPosition(Currency $currency, string $amount, string $avg, ?BotOrder $order = null): array
{
    if (! $order) {
        $user = User::factory()->create();
        BotWallet::create([
            'user_id'           => $user->id,
            'balance'           => '100',
            'principal_balance' => '100',
            'profit_balance'    => '0',
            'locked_balance'    => '0',
        ]);
        $order = BotOrder::create([
            'user_id'           => $user->id,
            'batch_uuid'        => (string) \Illuminate\Support\Str::uuid(),
            'total_amount_usdt' => '100',
            'alpha_snapshot'    => 0.15,
            'status'            => 'PENDING',
            'triggered_by'      => 'MANUAL',
        ]);
    }

    $allocated = bcmul($amount, $avg, 8);
    BotWallet::where('user_id', $order->user_id)->increment('locked_balance', $allocated);

    $execution = BotBuyExecution::create([
        'bot_order_id'    => $order->id,
        'currency_id'     => $currency->id,
        'signal_snapshot' => [],
        'allocated_usdt'  => $allocated,
        'filled_amount'   => $amount,
        'avg_buy_price'   => $avg,
        'status'          => BotBuyExecution::STATUS_BOUGHT,
    ]);

    $sell = BotSellOrder::create([
        'bot_buy_execution_id' => $execution->id,
        'exchange_order_id'    => 'ex-'.$execution->id,
        'target_type'          => 'percent',
        'target_value'         => 20,
        'share_percent'        => 100,
        'amount_to_sell'       => $amount,
        'status'               => BotSellOrder::STATUS_OPEN,
    ]);

    return ['user' => User::find($order->user_id), 'order' => $order, 'execution' => $execution, 'sell' => $sell];
}

function ccExchange(string $slug, string $name): void
{
    $row = Exchange::query()->where('slug', $slug)->first();
    if ($row) {
        $row->forceFill(['name' => $name])->save();

        return;
    }

    Exchange::forceCreate([
        'name'      => $name,
        'slug'      => $slug,
        'priority'  => 1,
        'is_active' => false,
    ]);
}

function ccStart(
    Currency $currency,
    bool $cancelOnExchange = false,
    bool $sellOnExchange = false,
    bool $payProfit = true,
    bool $deductLoss = false,
): BotCurrencyCancellation {
    return app(BotCurrencyCancelService::class)
        ->start($currency, $cancelOnExchange, $sellOnExchange, 'delisted on reference exchange', 7, 'admin@test', $payProfit, $deductLoss)
        ->fresh();
}

/** Balance the user can actually withdraw or trade with. */
function ccFree(User $user): float
{
    $wallet = BotWallet::where('user_id', $user->id)->firstOrFail();

    return (float) bcsub((string) $wallet->balance, (string) $wallet->locked_balance, 8);
}

it('refunds principal plus profit minus performance fee, without touching the exchange', function () {
    $x = ccCurrency('XXX');
    $signal = ccSignal($x);
    ['user' => $user, 'order' => $order, 'execution' => $execution, 'sell' => $sell] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '2.5'); // 20 USDT → 25 USDT

    $run = ccStart($x);

    expect($run->status)->toBe(BotCurrencyCancellation::STATUS_DONE);
    expect($run->details['errors'])->toBe([]);
    expect($run->price_source)->toBe(BotCurrencyCancellation::PRICE_LIVE);
    expect((float) $run->total_refund)->toBe(24.0);
    expect((float) $run->total_performance_fee)->toBe(1.0);

    $wallet = BotWallet::where('user_id', $user->id)->first();
    expect((float) $wallet->locked_balance)->toBe(0.0);
    expect((float) $wallet->balance)->toBe(104.0); // free = 100 − 0 + 4 net profit

    $sell->refresh();
    expect($sell->status)->toBe(BotSellOrder::STATUS_CANCELED);
    expect($sell->cancel_reason)->toBe(BotSellOrder::CANCEL_ADMIN_CURRENCY);
    expect($sell->bot_currency_cancellation_id)->toBe($run->id);

    $settlement = BotTradeSettlement::where('bot_sell_order_id', $sell->id)->first();
    expect((float) $settlement->net_pnl)->toBe(4.0);
    expect((float) $settlement->referral_fee)->toBe(0.0);

    expect($execution->fresh()->status)->toBe(BotBuyExecution::STATUS_CLOSED);
    expect($order->fresh()->status)->toBe('CANCELED');
    expect($order->fresh()->cancel_source)->toBe(BotOrder::CANCEL_SOURCE_ADMIN);
    expect($order->fresh()->description)->toContain('delisted on reference exchange');
    expect($signal->fresh()->is_active)->toBeFalse();

    expect($this->fake->cancels)->toBeEmpty();
    expect($this->fake->marketSells)->toBeEmpty();
});

it('refunds exactly the principal when the coin is at a loss', function () {
    $x = ccCurrency('XXX');
    ['user' => $user] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '1.5'); // 20 USDT → 15 USDT

    $run = ccStart($x);

    expect((float) $run->total_refund)->toBe(20.0);
    expect((float) $run->total_performance_fee)->toBe(0.0);

    $wallet = BotWallet::where('user_id', $user->id)->first();
    expect((float) $wallet->balance)->toBe(100.0);
    expect((float) $wallet->locked_balance)->toBe(0.0);
});

it('refunds only the principal of a coin in profit when profit payout is off', function () {
    $x = ccCurrency('XXX');
    ['user' => $user, 'sell' => $sell] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '2.5'); // 20 USDT → 25 USDT

    $run = app(BotCurrencyCancelService::class)
        ->start($x, false, false, 'delisted', 7, 'admin@test', payProfit: false)
        ->fresh();

    expect($run->status)->toBe(BotCurrencyCancellation::STATUS_DONE);
    expect($run->pay_profit)->toBeFalse();
    expect((float) $run->total_refund)->toBe(20.0);
    expect((float) $run->total_performance_fee)->toBe(0.0);

    $wallet = BotWallet::where('user_id', $user->id)->first();
    expect((float) $wallet->balance)->toBe(100.0);
    expect((float) $wallet->locked_balance)->toBe(0.0);

    $settlement = BotTradeSettlement::where('bot_sell_order_id', $sell->id)->first();
    expect((float) $settlement->net_pnl)->toBe(0.0);
    expect((float) $settlement->performance_fee)->toBe(0.0);
    expect((float) $settlement->gross_revenue)->toBe(20.0);
});

it('cancels tiers on the exchange and market-sells all users in one order at its fill price', function () {
    $x = ccCurrency('XXX');
    ['user' => $u1, 'sell' => $s1] = ccPosition($x, '10', '2');
    ['user' => $u2, 'sell' => $s2] = ccPosition($x, '5', '2');
    Cache::put('market:price:XXXUSDT', '9');
    $this->fake->marketSellAvgPrice = '3';

    $run = ccStart($x, cancelOnExchange: true, sellOnExchange: true);

    expect($this->fake->cancels)->toHaveCount(2);
    expect($this->fake->marketSells)->toHaveCount(1);
    expect((float) $this->fake->marketSells[0]['baseAmount'])->toBe(15.0);

    expect($run->price_source)->toBe(BotCurrencyCancellation::PRICE_MARKET_SELL);
    expect((float) $run->settlement_price)->toBe(3.0);
    expect($run->users_count)->toBe(2);

    // u1: 20 → 30, profit 10, fee 2 → +8 ; u2: 10 → 15, profit 5, fee 1 → +4
    expect((float) BotWallet::where('user_id', $u1->id)->value('balance'))->toBe(108.0);
    expect((float) BotWallet::where('user_id', $u2->id)->value('balance'))->toBe(104.0);
});

it('only cancels the tiers on the exchange when selling is off', function () {
    $x = ccCurrency('XXX');
    ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '2');

    $run = ccStart($x, cancelOnExchange: true);

    expect($this->fake->cancels)->toHaveCount(1);
    expect($this->fake->marketSells)->toBeEmpty();
    expect($run->price_source)->toBe(BotCurrencyCancellation::PRICE_LIVE);
});

it('leaves a tier that already filled on the exchange OPEN for the regular sync', function () {
    $x = ccCurrency('XXX');
    ['sell' => $filled] = ccPosition($x, '10', '2');
    ['sell' => $open]   = ccPosition($x, '5', '2');
    Cache::put('market:price:XXXUSDT', '2');
    $this->fake->setStatus((string) $filled->exchange_order_id, new ExchangeOrderResult(
        (string) $filled->exchange_order_id, ExchangeOrderStatus::FILLED, '10', '2.4',
    ));

    $run = ccStart($x, cancelOnExchange: true, sellOnExchange: true);

    expect($filled->fresh()->status)->toBe(BotSellOrder::STATUS_OPEN);
    expect($open->fresh()->status)->toBe(BotSellOrder::STATUS_CANCELED);
    expect($run->skipped_count)->toBe(1);
    expect((float) $this->fake->marketSells[0]['baseAmount'])->toBe(5.0);
});

it('only touches the chosen coin and keeps the order open while other coins remain', function () {
    $x = ccCurrency('XXX');
    $y = ccCurrency('YYY');
    ['order' => $order, 'sell' => $sx] = ccPosition($x, '10', '2');
    ['sell' => $sy] = ccPosition($y, '4', '5', $order);
    Cache::put('market:price:XXXUSDT', '2');

    ccStart($x);

    expect($sx->fresh()->status)->toBe(BotSellOrder::STATUS_CANCELED);
    expect($sy->fresh()->status)->toBe(BotSellOrder::STATUS_OPEN);
    expect($order->fresh()->status)->toBe('PENDING');
});

it('refuses to start while a buy of the coin is still in flight', function () {
    $x = ccCurrency('XXX');
    ['order' => $order] = ccPosition($x, '10', '2');
    BotBuyExecution::create([
        'bot_order_id'    => $order->id,
        'currency_id'     => $x->id,
        'signal_snapshot' => [],
        'allocated_usdt'  => '10',
        'status'          => BotBuyExecution::STATUS_BUYING,
    ]);

    expect(fn () => ccStart($x))->toThrow(\DomainException::class);
    expect(BotCurrencyCancellation::count())->toBe(0);
});

it('rejects selling on the exchange without canceling the tiers there first', function () {
    $x = ccCurrency('XXX');
    ccPosition($x, '10', '2');

    expect(fn () => ccStart($x, cancelOnExchange: false, sellOnExchange: true))->toThrow(\DomainException::class);
});

it('previews the per-user refund at the live price', function () {
    $x = ccCurrency('XXX');
    ccPosition($x, '10', '2');
    ccPosition($x, '5', '2');
    Cache::put('market:price:XXXUSDT', '2.5');

    $preview = app(BotCurrencyCancelService::class)->preview($x);

    expect($preview['totals']['users'])->toBe(2);
    expect($preview['totals']['sell_orders'])->toBe(2);
    expect((float) $preview['totals']['refund'])->toBe(36.0); // 24 + 12
    expect($preview['totals']['profit_tiers'])->toBe(2);
    expect($preview['users'])->toHaveCount(2);
    expect($preview['reference_exchanges'][0]['name'])->toBe('نامشخص');
    expect($preview['cancel_exchange']['slug'])->toBe('fake');
});

it('names the reference exchange the open sell tiers sit on', function () {
    $x = ccCurrency('XXX');
    $placed = ccPosition($x, '10', '2');
    $waiting = ccPosition($x, '5', '2');
    $placed['sell']->update(['exchange' => BotSellOrder::EXCHANGE_BINANCE]);
    $waiting['sell']->update([
        'exchange'          => BotSellOrder::EXCHANGE_BINANCE,
        'exchange_order_id' => null,
        'placement_status'  => BotSellOrder::PLACEMENT_WAITING,
    ]);
    Cache::put('market:price:XXXUSDT', '2.5');
    $this->fake->exchangeName = BotSellOrder::EXCHANGE_BINANCE;
    ccExchange('binance', 'Binance');

    $preview = app(BotCurrencyCancelService::class)->preview($x);

    expect($preview['reference_exchanges'])->toHaveCount(1)
        ->and($preview['reference_exchanges'][0])->toMatchArray([
            'slug'        => 'binance',
            'name'        => 'Binance',
            'sell_orders' => 2,
            'placed'      => 1,
            'waiting'     => 1,
        ])
        ->and($preview['cancel_exchange'])->toBe(['slug' => 'binance', 'name' => 'Binance'])
        ->and(collect($preview['users'])->pluck('exchanges')->all())->toBe([['Binance'], ['Binance']]);
});

it('lists each reference exchange when open tiers are split across exchanges', function () {
    $x = ccCurrency('YYY');
    $binance = ccPosition($x, '10', '2');
    $coinex = ccPosition($x, '4', '2');
    $binance['sell']->update(['exchange' => 'binance']);
    $coinex['sell']->update(['exchange' => 'coinex']);
    ccExchange('coinex', 'CoinEx');
    ccExchange('binance', 'Binance');

    $bySlug = collect(app(BotCurrencyCancelService::class)->preview($x)['reference_exchanges'])->keyBy('slug');

    expect($bySlug->keys()->sort()->values()->all())->toBe(['binance', 'coinex'])
        ->and($bySlug['binance']['name'])->toBe('Binance')
        ->and($bySlug['binance']['placed'])->toBe(1)
        ->and($bySlug['coinex']['name'])->toBe('CoinEx')
        ->and($bySlug['coinex']['placed'])->toBe(1);
});

/* ── deduct_loss: who bears the loss of a tier that is under water. ── */

it('absorbs the loss by default and books the tier at cost', function () {
    $x = ccCurrency('XXX');
    ['user' => $user, 'sell' => $sell] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '1.5'); // 20 USDT → 15 USDT

    $run = ccStart($x);

    expect($run->deduct_loss)->toBeFalse()
        ->and((float) $run->total_refund)->toBe(20.0)
        ->and(ccFree($user))->toBe(100.0);

    $settlement = BotTradeSettlement::where('bot_sell_order_id', $sell->id)->sole();
    expect((float) $settlement->net_pnl)->toBe(0.0)
        ->and((float) $settlement->gross_revenue)->toBe(20.0)
        ->and((float) $settlement->cost_basis)->toBe(20.0);
});

it('takes the loss out of the refund when deduct_loss is on', function () {
    $x = ccCurrency('XXX');
    ['user' => $user, 'order' => $order, 'execution' => $execution, 'sell' => $sell] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '1.5'); // 20 USDT → 15 USDT
    expect(ccFree($user))->toBe(80.0);

    $run = ccStart($x, deductLoss: true);

    expect($run->status)->toBe(BotCurrencyCancellation::STATUS_DONE)
        ->and($run->details['errors'])->toBe([])
        ->and($run->deduct_loss)->toBeTrue()
        ->and((float) $run->total_principal)->toBe(20.0)
        ->and((float) $run->total_refund)->toBe(15.0)
        ->and((float) $run->total_performance_fee)->toBe(0.0);

    $wallet = BotWallet::where('user_id', $user->id)->first();
    expect((float) $wallet->balance)->toBe(95.0)
        ->and((float) $wallet->locked_balance)->toBe(0.0)
        ->and((float) $wallet->profit_balance)->toBe(0.0)
        ->and(ccFree($user))->toBe(95.0); // 80 free + 15 refunded

    $settlement = BotTradeSettlement::where('bot_sell_order_id', $sell->id)->sole();
    expect((float) $settlement->net_pnl)->toBe(-5.0)
        ->and((float) $settlement->gross_revenue)->toBe(15.0)
        ->and((float) $settlement->cost_basis)->toBe(20.0)
        ->and((float) $settlement->performance_fee)->toBe(0.0)
        ->and((float) $settlement->cancel_fee)->toBe(0.0);

    // The loss is the market's, not revenue of the exchange: nothing is ledgered or credited.
    expect(Transaction::count())->toBe(0)
        ->and((float) Wallet::where('user_id', config('bitexroom.user_id'))->sole()->balance)->toBe(0.0);

    expect($sell->fresh()->status)->toBe(BotSellOrder::STATUS_CANCELED)
        ->and($execution->fresh()->status)->toBe(BotBuyExecution::STATUS_CLOSED)
        ->and($order->fresh()->status)->toBe('CANCELED');
});

it('applies the profit and loss choices independently', function (bool $payProfit, bool $deductLoss, string $price, float $refund, float $fee) {
    $x = ccCurrency('XXX');
    ['user' => $user] = ccPosition($x, '10', '2'); // principal 20
    Cache::put('market:price:XXXUSDT', $price);

    $run = ccStart($x, payProfit: $payProfit, deductLoss: $deductLoss);

    expect($run->pay_profit)->toBe($payProfit)
        ->and($run->deduct_loss)->toBe($deductLoss)
        ->and((float) $run->total_refund)->toBe($refund)
        ->and((float) $run->total_performance_fee)->toBe($fee)
        ->and(ccFree($user))->toBe(80.0 + $refund);
})->with([
    'profit, pay, absorb'         => [true, false, '2.5', 24.0, 1.0],
    'profit, pay, deduct'         => [true, true, '2.5', 24.0, 1.0],
    'profit, no pay, absorb'      => [false, false, '2.5', 20.0, 0.0],
    'profit, no pay, deduct'      => [false, true, '2.5', 20.0, 0.0],
    'loss, pay, absorb'           => [true, false, '1.5', 20.0, 0.0],
    'loss, pay, deduct'           => [true, true, '1.5', 15.0, 0.0],
    'loss, no pay, absorb'        => [false, false, '1.5', 20.0, 0.0],
    'loss, no pay, deduct'        => [false, true, '1.5', 15.0, 0.0],
    'break-even, pay, deduct'     => [true, true, '2', 20.0, 0.0],
    'break-even, no pay, deduct'  => [false, true, '2', 20.0, 0.0],
]);

it('charges only the users whose own buy price is above the settlement price', function () {
    $x = ccCurrency('XXX');
    ['user' => $winner] = ccPosition($x, '10', '1'); // 10 → 15, profit 5, fee 1
    ['user' => $loser]  = ccPosition($x, '10', '2'); // 20 → 15, loss 5
    ['user' => $even]   = ccPosition($x, '10', '1.5');
    Cache::put('market:price:XXXUSDT', '1.5');

    $run = ccStart($x, deductLoss: true);

    expect(ccFree($winner))->toBe(104.0)
        ->and(ccFree($loser))->toBe(95.0)
        ->and(ccFree($even))->toBe(100.0)
        ->and((float) $run->total_refund)->toBe(44.0) // 14 + 15 + 15
        ->and((float) $run->total_performance_fee)->toBe(1.0);
});

it('settles each buy of the same user on its own, never netting a loss against a profit', function () {
    $x = ccCurrency('XXX');
    ['user' => $user, 'order' => $order, 'sell' => $up] = ccPosition($x, '10', '1'); // +5 → +4 after fee
    ['sell' => $down] = ccPosition($x, '10', '2', $order); // −5
    Cache::put('market:price:XXXUSDT', '1.5');

    ccStart($x, deductLoss: true);

    expect((float) BotTradeSettlement::where('bot_sell_order_id', $up->id)->sole()->net_pnl)->toBe(4.0)
        ->and((float) BotTradeSettlement::where('bot_sell_order_id', $down->id)->sole()->net_pnl)->toBe(-5.0);

    $wallet = BotWallet::where('user_id', $user->id)->first();
    expect((float) $wallet->balance)->toBe(99.0)
        ->and((float) $wallet->profit_balance)->toBe(4.0)
        ->and((float) $wallet->locked_balance)->toBe(0.0);
});

it('deducts the loss of the still open tiers only, and frees exactly their share of the principal', function () {
    $x = ccCurrency('XXX');
    ['user' => $user, 'execution' => $execution, 'sell' => $first] = ccPosition($x, '10', '2');
    $first->update(['amount_to_sell' => '5', 'status' => BotSellOrder::STATUS_FILLED]);
    BotWallet::where('user_id', $user->id)->update(['locked_balance' => '10']); // the FILLED half was released
    foreach (['3', '2'] as $i => $amount) {
        BotSellOrder::create([
            'bot_buy_execution_id' => $execution->id,
            'exchange_order_id'    => 'tier-'.$i,
            'target_type'          => 'percent',
            'target_value'         => 30 + $i,
            'share_percent'        => 25,
            'amount_to_sell'       => $amount,
            'status'               => BotSellOrder::STATUS_OPEN,
        ]);
    }
    Cache::put('market:price:XXXUSDT', '1.5');

    $run = ccStart($x, deductLoss: true);

    expect($run->sell_orders_count)->toBe(2)
        ->and((float) $run->total_principal)->toBe(10.0)
        ->and((float) $run->total_refund)->toBe(7.5)
        ->and(ccFree($user))->toBe(97.5)
        ->and((float) BotWallet::where('user_id', $user->id)->value('locked_balance'))->toBe(0.0)
        ->and($first->fresh()->status)->toBe(BotSellOrder::STATUS_FILLED)
        ->and(BotTradeSettlement::where('bot_sell_order_id', $first->id)->exists())->toBeFalse();
});

it('charges the price loss but never the base-coin buy fee', function () {
    $x = ccCurrency('XXX');
    ['user' => $user, 'execution' => $execution, 'sell' => $sell] = ccPosition($x, '10', '2');
    // 20 USDT bought 10 XXX, 0.1 XXX of it went to the exchange as fee.
    $execution->update(['filled_amount' => '9.9', 'buy_ref_exchange_fee' => '0.2', 'buy_ref_exchange_fee_currency' => 'XXX']);
    $sell->update(['amount_to_sell' => '9.9']);
    Cache::put('market:price:XXXUSDT', '1.5');

    $run = ccStart($x, deductLoss: true);

    // loss = 9.9 × 0.5 = 4.95; the 0.2 USDT fee stays with the exchange.
    expect((float) $run->total_principal)->toBe(20.0)
        ->and((float) $run->total_refund)->toBe(15.05)
        ->and(ccFree($user))->toBe(95.05)
        ->and((float) BotWallet::where('user_id', $user->id)->value('locked_balance'))->toBe(0.0);
});

it('computes the loss from the real market-sell price, not the live price', function () {
    $x = ccCurrency('XXX');
    ['user' => $user] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '2.5'); // looked like a profit in the preview
    $this->fake->marketSellAvgPrice = '1.8';

    $run = ccStart($x, cancelOnExchange: true, sellOnExchange: true, deductLoss: true);

    expect($run->price_source)->toBe(BotCurrencyCancellation::PRICE_MARKET_SELL)
        ->and((float) $run->total_refund)->toBe(18.0)
        ->and(ccFree($user))->toBe(98.0);
});

it('falls back to the live price for the loss when the market sell fails', function () {
    $x = ccCurrency('XXX');
    ['user' => $user] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '1.5');
    $this->fake->failNextMarketSell = true;

    $run = ccStart($x, cancelOnExchange: true, sellOnExchange: true, deductLoss: true);

    expect($run->status)->toBe(BotCurrencyCancellation::STATUS_DONE)
        ->and($run->sell_error)->toContain('forced failure')
        ->and($run->price_source)->toBe(BotCurrencyCancellation::PRICE_LIVE)
        ->and((float) $run->total_refund)->toBe(15.0)
        ->and(ccFree($user))->toBe(95.0);
});

it('never charges a loss without a live price, and leaves the exchange and the wallet untouched', function (bool $onExchange) {
    $x = ccCurrency('XXX');
    ['user' => $user, 'sell' => $sell] = ccPosition($x, '10', '2');
    $this->fake->failNextMarketSell = true; // would have settled at a zero price

    $run = ccStart($x, cancelOnExchange: $onExchange, sellOnExchange: $onExchange, deductLoss: true);

    expect($run->status)->toBe(BotCurrencyCancellation::STATUS_FAILED)
        ->and($run->error)->not->toBeEmpty()
        ->and($this->fake->cancels)->toBeEmpty()
        ->and($this->fake->marketSells)->toBeEmpty()
        ->and($sell->fresh()->status)->toBe(BotSellOrder::STATUS_OPEN)
        ->and(BotTradeSettlement::count())->toBe(0)
        ->and(ccFree($user))->toBe(80.0);
})->with(['live-price settlement' => false, 'market sell' => true]);

it('still sells on the exchange without a live price when the exchange absorbs the loss', function () {
    $x = ccCurrency('XXX');
    ['user' => $user] = ccPosition($x, '10', '2');
    $this->fake->marketSellAvgPrice = '1.5';

    $run = ccStart($x, cancelOnExchange: true, sellOnExchange: true);

    expect($run->status)->toBe(BotCurrencyCancellation::STATUS_DONE)
        ->and((float) $run->total_refund)->toBe(20.0)
        ->and(ccFree($user))->toBe(100.0);
});

it('values the partially filled part of a tier at its own fill price before charging a loss', function (string $filled, bool $deductLoss, float $refund) {
    $x = ccCurrency('XXX');
    ['user' => $user, 'sell' => $sell] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '1.5');
    $this->fake->marketSellAvgPrice = '1.5';
    $this->fake->setStatus((string) $sell->exchange_order_id, new ExchangeOrderResult(
        (string) $sell->exchange_order_id, ExchangeOrderStatus::CANCELED, $filled, '2.4',
    ));

    $run = ccStart($x, cancelOnExchange: true, sellOnExchange: true, deductLoss: $deductLoss);

    expect((float) $this->fake->marketSells[0]['baseAmount'])->toBe(10.0 - (float) $filled)
        ->and((float) $run->total_refund)->toBe($refund)
        ->and((float) $run->total_performance_fee)->toBe(0.0)
        ->and(ccFree($user))->toBe(80.0 + $refund);
})->with([
    '4 × 2.4 + 6 × 1.5 = 18.6'                  => ['4', true, 18.6],
    '6 × 2.4 + 4 × 1.5 = 20.4, no loss, no profit' => ['6', true, 20.0],
    'absorbed loss ignores the partial fill'    => ['4', false, 20.0],
]);

it('does not charge a tier that already filled on the exchange', function () {
    $x = ccCurrency('XXX');
    ['user' => $filledUser, 'sell' => $filled] = ccPosition($x, '10', '2');
    ['user' => $openUser] = ccPosition($x, '5', '2');
    Cache::put('market:price:XXXUSDT', '1.5');
    $this->fake->setStatus((string) $filled->exchange_order_id, new ExchangeOrderResult(
        (string) $filled->exchange_order_id, ExchangeOrderStatus::FILLED, '10', '2.4',
    ));

    $run = ccStart($x, cancelOnExchange: true, deductLoss: true);

    expect($run->skipped_count)->toBe(1)
        ->and($filled->fresh()->status)->toBe(BotSellOrder::STATUS_OPEN)
        ->and((float) BotWallet::where('user_id', $filledUser->id)->value('balance'))->toBe(100.0)
        ->and((float) BotWallet::where('user_id', $openUser->id)->value('balance'))->toBe(97.5);
});

it('leaves the principal locked in other coins alone while charging a loss', function () {
    $x = ccCurrency('XXX');
    $y = ccCurrency('YYY');
    ['user' => $user, 'order' => $order] = ccPosition($x, '10', '2');
    ['sell' => $sy] = ccPosition($y, '4', '5', $order);
    Cache::put('market:price:XXXUSDT', '1.5');
    Cache::put('market:price:YYYUSDT', '1');

    ccStart($x, deductLoss: true);

    $wallet = BotWallet::where('user_id', $user->id)->first();
    expect((float) $wallet->balance)->toBe(95.0)
        ->and((float) $wallet->locked_balance)->toBe(20.0)
        ->and($sy->fresh()->status)->toBe(BotSellOrder::STATUS_OPEN);
});

it('charges the loss once even when the job is delivered again', function () {
    $x = ccCurrency('XXX');
    ['user' => $user] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '1.5');

    $run = ccStart($x, deductLoss: true);
    app(BotCurrencyCancelService::class)->run($run->id);

    expect(BotTradeSettlement::count())->toBe(1)
        ->and(ccFree($user))->toBe(95.0);
    expect(fn () => ccStart($x, deductLoss: true))->toThrow(\DomainException::class); // nothing left to cancel
});

it('previews the loss apart from the profit and changes nothing', function () {
    $x = ccCurrency('XXX');
    ['user' => $user, 'order' => $order] = ccPosition($x, '10', '1'); // +5, fee 1
    ccPosition($x, '10', '2', $order);                                // −5
    ccPosition($x, '4', '2');                                         // −2, another user
    Cache::put('market:price:XXXUSDT', '1.5');

    $preview = app(BotCurrencyCancelService::class)->preview($x);
    $mixed   = collect($preview['users'])->firstWhere('user_id', $user->id);

    expect($preview['totals']['profit_tiers'])->toBe(1)
        ->and($preview['totals']['loss_tiers'])->toBe(2)
        ->and((float) $preview['totals']['loss'])->toBe(7.0)
        ->and((float) $preview['totals']['refund'])->toBe(42.0) // loss absorbed: 38 + 4
        ->and((float) $mixed['gross_pnl'])->toBe(0.0)
        ->and((float) $mixed['loss'])->toBe(5.0)
        ->and((float) $mixed['refund'])->toBe(34.0);

    expect(BotCurrencyCancellation::count())->toBe(0)
        ->and(BotTradeSettlement::count())->toBe(0);

    // What the modal shows for "deduct the loss" (refund − loss) is what the run pays.
    $run = ccStart($x, deductLoss: true);
    expect((float) $run->total_refund)->toBe(42.0 - 7.0);
});

it('keeps the refund exact, and never below zero beyond rounding, for any price and amount', function () {
    mt_srand(20261223);
    $settlement = app(SettlementService::class);

    for ($i = 0; $i < 3000; $i++) {
        $digits = mt_rand(0, 7);
        $avg    = bcdiv((string) mt_rand(1, 99999999), bcpow('10', (string) $digits), 8);
        $price  = bcdiv(bcmul($avg, (string) mt_rand(0, 2000), 12), '1000', 8); // −100% … +100%
        $filled = bcdiv((string) mt_rand(1, 999999999), bcpow('10', (string) mt_rand(0, 7)), 8);
        $amount = bcdiv(bcmul($filled, (string) mt_rand(1, 100), 8), '100', 8);
        if (bccomp($amount, '0', 8) <= 0) {
            continue;
        }

        $execution = new BotBuyExecution([
            'allocated_usdt' => bcadd(bcmul($filled, $avg, 8), '0.00000001', 8),
            'filled_amount'  => $filled,
            'avg_buy_price'  => $avg,
        ]);
        $b = fn (bool $pay, bool $deduct) => $settlement->currencyCancelBreakdown($execution, $amount, $price, '22', $pay, $deduct);

        foreach ([true, false] as $pay) {
            $absorbed = $b($pay, false);
            $deducted = $b($pay, true);
            $context  = "avg={$avg} price={$price} filled={$filled} amount={$amount}";

            // Turning the option on costs the user the loss and nothing else.
            expect(bccomp(bcsub($absorbed['refund'], $deducted['refund'], 8), $deducted['loss'], 8))->toBe(0, $context);
            // Absorbed: the user never gets less than the principal.
            expect(bccomp($absorbed['refund'], $absorbed['principal'], 8))->toBeGreaterThanOrEqual(0, $context);
            // Every settlement row balances, and a loss never carries a fee.
            foreach ([$absorbed, $deducted] as $row) {
                $net = bcsub(bcsub($row['gross_revenue'], $row['cost_basis'], 8), $row['performance_fee'], 8);
                expect(bccomp($net, $row['net_pnl'], 8))->toBe(0, $context);
                if (bccomp($row['loss'], '0', 8) > 0) {
                    expect(bccomp($row['performance_fee'], '0', 8))->toBe(0, $context);
                }
            }
            expect(bccomp($deducted['refund'], '-0.00001', 8))->toBeGreaterThanOrEqual(0, $context);
        }
    }
});

/* ── Internal endpoint the admin panel calls. ── */

it('passes deduct_loss from the internal endpoint to the run', function (array $payload, bool $expected) {
    config(['smart-bot.internal_admin_token' => 'test-token']);
    $x = ccCurrency('XXX');
    ['user' => $user] = ccPosition($x, '10', '2');
    Cache::put('market:price:XXXUSDT', '1.5');

    $this->postJson("/api/internal/bot-admin/currencies/{$x->id}/cancel", $payload + [
        'cancel_on_exchange' => false,
        'sell_on_exchange'   => false,
        'pay_profit'         => true,
        'reason'             => 'delisted',
    ], ['X-Internal-Token' => 'test-token'])->assertOk()->assertJson(['ok' => true]);

    expect(BotCurrencyCancellation::sole()->deduct_loss)->toBe($expected)
        ->and(ccFree($user))->toBe($expected ? 95.0 : 100.0);
})->with([
    'on'                              => [['deduct_loss' => true], true],
    'off'                             => [['deduct_loss' => false], false],
    'omitted → the exchange absorbs it' => [[], false],
]);

it('rejects a deduct_loss that is not a boolean', function () {
    config(['smart-bot.internal_admin_token' => 'test-token']);
    $x = ccCurrency('XXX');
    ccPosition($x, '10', '2');

    $this->postJson("/api/internal/bot-admin/currencies/{$x->id}/cancel", [
        'cancel_on_exchange' => false,
        'sell_on_exchange'   => false,
        'deduct_loss'        => 'maybe',
        'reason'             => 'delisted',
    ], ['X-Internal-Token' => 'test-token'])->assertStatus(422);

    expect(BotCurrencyCancellation::count())->toBe(0);
});
