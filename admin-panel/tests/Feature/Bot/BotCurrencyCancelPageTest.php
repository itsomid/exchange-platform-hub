<?php

namespace Tests\Feature\Bot;

use App\Http\Middleware\AdminTwoFactorAuth;
use App\Http\Middleware\CheckUserActivation;
use App\Models\Admin;
use App\Models\Bot\BotBuyExecution;
use App\Models\Bot\BotCurrencyCancellation;
use App\Models\Bot\BotOrder;
use App\Models\Bot\BotSellOrder;
use App\Models\Bot\BotTradeSettlement;
use App\Models\Currency;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class BotCurrencyCancelPageTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;
    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        // Auth + bot-management permission stay enforced; only the 2FA / account
        // activation gates (not under test here) are bypassed.
        $this->withoutMiddleware([AdminTwoFactorAuth::class, CheckUserActivation::class]);

        Permission::firstOrCreate(
            ['name' => 'bot-management', 'guard_name' => 'admin'],
            ['persian_name' => 'مدیریت ربات معاملاتی']
        );
        $this->admin = Admin::factory()->create();
        $this->admin->givePermissionTo('bot-management');
        $this->admin->setAttribute('avatar', null); // read by the dashboard layout

        $this->currency = Currency::factory()->create(['symbol' => 'ZZZ']);

        $order = BotOrder::forceCreate([
            'user_id'           => User::factory()->create()->id,
            'batch_uuid'        => (string) \Illuminate\Support\Str::uuid(),
            'total_amount_usdt' => '100',
            'alpha_snapshot'    => 0.15,
            'status'            => 'PENDING',
            'triggered_by'      => 'MANUAL',
        ]);
        $execution = BotBuyExecution::forceCreate([
            'bot_order_id'    => $order->id,
            'currency_id'     => $this->currency->id,
            'signal_snapshot' => [],
            'allocated_usdt'  => '20',
            'filled_amount'   => '10',
            'avg_buy_price'   => '2',
            'status'          => 'BOUGHT',
        ]);
        BotSellOrder::forceCreate([
            'bot_buy_execution_id' => $execution->id,
            'target_type'          => 'percent',
            'target_value'         => 20,
            'share_percent'        => 100,
            'amount_to_sell'       => '10',
            'status'               => 'OPEN',
        ]);
    }

    public function test_index_lists_bought_coins_with_open_position(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.bot.currency.index'))
            ->assertOk()
            ->assertSee('ZZZ')
            ->assertSee('reference_exchanges', false)
            ->assertSee('صرافی مرجع این سفارش‌ها', false)
            ->assertSee('id="ccDeductLoss"', false)
            ->assertSee('کسر ضرر از پول برگشتی کاربر', false)
            ->assertSee(route('admin.bot.currency.cancel', $this->currency->id), false)
            ->assertSee(route('admin.bot.currency.excel-export'), false);
    }

    public function test_index_marks_coins_whose_open_tiers_are_still_on_coinex(): void
    {
        BotSellOrder::query()->update(['exchange' => BotSellOrder::EXCHANGE_BINANCE]);

        $coinex = Currency::factory()->create(['symbol' => 'CCC']);
        $this->openTier($coinex, BotSellOrder::EXCHANGE_COINEX);

        $binance = Currency::factory()->create(['symbol' => 'BBB']);
        $this->openTier($binance, BotSellOrder::EXCHANGE_BINANCE);

        $canceled = Currency::factory()->create(['symbol' => 'DDD']);
        $this->openTier($canceled, BotSellOrder::EXCHANGE_COINEX, 'CANCELED');

        $html = $this->actingAs($this->admin, 'admin')
            ->get(route('admin.bot.currency.index'))
            ->assertOk()
            ->assertSee('فقط پله باز روی CoinEx', false)
            ->assertSee('ردیف‌های زرد هنوز پله فروش باز روی CoinEx دارند.', false)
            ->assertSee('جامانده در', false)
            ->assertSee('<span dir="ltr">coinex</span>', false)
            ->assertSee('<span dir="ltr">1</span>', false)
            ->assertDontSee('CoinEx · 1 پله', false)
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/<tr class="table-warning"[^>]*data-search="ccc [^"]*"[^>]*data-coinex="1"/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<tr class="table-warning"[^>]*data-search="bbb /',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<tr class="table-warning"[^>]*data-search="ddd /',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<tr class="table-warning"[^>]*data-search="zzz /',
            $html
        );
    }

    public function test_excel_export_downloads_all_currency_rows(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.bot.currency.excel-export'))
            ->assertOk()
            ->assertDownload();
    }

    public function test_cancel_requires_a_reason(): void
    {
        Http::fake();

        $this->actingAs($this->admin, 'admin')
            ->postJson(route('admin.bot.currency.cancel', $this->currency->id), [
                'cancel_on_exchange' => true,
                'sell_on_exchange'   => false,
                'reason'             => '',
            ])
            ->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_cancel_forwards_admin_choices_to_api_service(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'cancellation_id' => 9, 'status' => 'PENDING'])]);

        $this->actingAs($this->admin, 'admin')
            ->postJson(route('admin.bot.currency.cancel', $this->currency->id), [
                'cancel_on_exchange' => true,
                'sell_on_exchange'   => true,
                'pay_profit'         => false,
                'deduct_loss'        => true,
                'reason'             => 'delisted',
            ])
            ->assertOk()
            ->assertJson(['ok' => true, 'cancellation_id' => 9]);

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), "/currencies/{$this->currency->id}/cancel")
            && $r['cancel_on_exchange'] === true
            && $r['sell_on_exchange'] === true
            && $r['pay_profit'] === false
            && $r['deduct_loss'] === true
            && $r['reason'] === 'delisted');
    }

    public function test_cancel_forwards_an_absorbed_loss_as_false(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'cancellation_id' => 9, 'status' => 'PENDING'])]);

        $this->actingAs($this->admin, 'admin')
            ->postJson(route('admin.bot.currency.cancel', $this->currency->id), [
                'cancel_on_exchange' => false,
                'sell_on_exchange'   => false,
                'pay_profit'         => true,
                'deduct_loss'        => false,
                'reason'             => 'delisted',
            ])
            ->assertOk();

        Http::assertSent(fn (HttpRequest $r) => $r['deduct_loss'] === false && $r['pay_profit'] === true);
    }

    public function test_cancel_is_refused_when_the_loss_choice_is_missing_or_invalid(): void
    {
        Http::fake();

        foreach ([[], ['deduct_loss' => 'maybe']] as $choice) {
            $this->actingAs($this->admin, 'admin')
                ->postJson(route('admin.bot.currency.cancel', $this->currency->id), $choice + [
                    'cancel_on_exchange' => false,
                    'sell_on_exchange'   => false,
                    'pay_profit'         => true,
                    'reason'             => 'delisted',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('deduct_loss');
        }

        Http::assertNothingSent();
    }

    public function test_history_and_status_show_who_bore_the_loss(): void
    {
        $deducted = $this->finishedRun(deductLoss: true);
        $absorbed = $this->finishedRun(deductLoss: false);
        // Runs recorded before the option existed were settled with the loss absorbed.
        $legacy = BotCurrencyCancellation::create(['currency_id' => $this->currency->id, 'reason' => 'old', 'status' => 'DONE']);

        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.bot.currency.index'))
            ->assertOk()
            ->assertSee('ضرر از پول برگشتی کاربر کسر می‌شود')
            ->assertSee('ضرر را صرافی متقبل می‌شود');

        foreach ([[$deducted, true], [$absorbed, false], [$legacy, false]] as [$run, $expected]) {
            $this->actingAs($this->admin, 'admin')
                ->getJson(route('admin.bot.currency.cancellation.status', $run->id))
                ->assertOk()
                ->assertJsonPath('cancellation.deduct_loss', $expected)
                ->assertJsonPath('cancellation.loss_mode', $expected
                    ? 'ضرر از پول برگشتی کاربر کسر می‌شود'
                    : 'ضرر را صرافی متقبل می‌شود');
        }
    }

    public function test_order_page_shows_the_loss_taken_from_the_user(): void
    {
        $this->settleOpenTier($this->finishedRun(deductLoss: true), grossRevenue: '15', netPnl: '-5');

        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.bot.order.show', BotOrder::sole()))
            ->assertOk()
            ->assertSee('ارز در ضرر بود')
            ->assertSee('<span class="font-number text-danger">5</span>', false)
            ->assertDontSee('دقیقاً اصل سرمایه به کاربر برگشت');
    }

    public function test_order_page_shows_a_full_refund_when_the_exchange_absorbed_the_loss(): void
    {
        $this->settleOpenTier($this->finishedRun(deductLoss: false), grossRevenue: '20', netPnl: '0');

        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.bot.order.show', BotOrder::sole()))
            ->assertOk()
            ->assertSee('دقیقاً اصل سرمایه به کاربر برگشت')
            ->assertDontSee('ارز در ضرر بود');
    }

    public function test_status_endpoint_returns_the_run(): void
    {
        $run = BotCurrencyCancellation::create([
            'currency_id' => $this->currency->id,
            'reason'      => 'delisted',
            'status'      => 'DONE',
        ]);

        $this->actingAs($this->admin, 'admin')
            ->getJson(route('admin.bot.currency.cancellation.status', $run->id))
            ->assertOk()
            ->assertJsonPath('cancellation.finished', true)
            ->assertJsonPath('cancellation.currency_symbol', 'ZZZ');
    }

    public function test_pending_run_whose_job_failed_elsewhere_is_marked_failed(): void
    {
        $run = $this->pendingRun(now()->subMinutes(5));
        DB::table('failed_jobs')->insert([
            'uuid'       => (string) \Illuminate\Support\Str::uuid(),
            'connection' => 'database',
            'queue'      => 'bot-settlement',
            'payload'    => $this->jobPayload($run->id),
            'exception'  => "Exception: Job is incomplete class\n#0 stack",
            'failed_at'  => now(),
        ]);

        $this->actingAs($this->admin, 'admin')
            ->getJson(route('admin.bot.currency.cancellation.status', $run->id))
            ->assertOk()
            ->assertJsonPath('cancellation.status', 'FAILED')
            ->assertJsonPath('cancellation.finished', true);

        $this->assertStringContainsString('Job is incomplete class', $run->fresh()->error);
    }

    public function test_pending_run_still_queued_or_just_created_is_left_alone(): void
    {
        $queued = $this->pendingRun(now()->subMinutes(5));
        DB::table('jobs')->insert([
            'queue'        => 'bot-settlement',
            'payload'      => $this->jobPayload($queued->id),
            'attempts'     => 0,
            'available_at' => now()->timestamp,
            'created_at'   => now()->timestamp,
        ]);
        $fresh = $this->pendingRun(now());

        $this->assertFalse($queued->failIfOrphaned());
        $this->assertFalse($fresh->failIfOrphaned());
        $this->assertSame('PENDING', $queued->fresh()->status);
        $this->assertSame('PENDING', $fresh->fresh()->status);
    }

    private function openTier(Currency $currency, string $exchange, string $status = 'OPEN'): void
    {
        $order = BotOrder::forceCreate([
            'user_id'           => User::factory()->create()->id,
            'batch_uuid'        => (string) \Illuminate\Support\Str::uuid(),
            'total_amount_usdt' => '100',
            'alpha_snapshot'    => 0.15,
            'status'            => 'PENDING',
            'triggered_by'      => 'MANUAL',
        ]);
        $execution = BotBuyExecution::forceCreate([
            'bot_order_id'    => $order->id,
            'currency_id'     => $currency->id,
            'signal_snapshot' => [],
            'allocated_usdt'  => '20',
            'filled_amount'   => '10',
            'avg_buy_price'   => '2',
            'status'          => $status === 'OPEN' ? 'BOUGHT' : 'CLOSED',
        ]);
        BotSellOrder::forceCreate([
            'bot_buy_execution_id' => $execution->id,
            'target_type'          => 'percent',
            'target_value'         => 20,
            'share_percent'        => 100,
            'amount_to_sell'       => '10',
            'status'               => $status,
            'exchange'             => $exchange,
        ]);
    }

    private function finishedRun(bool $deductLoss): BotCurrencyCancellation
    {
        return BotCurrencyCancellation::create([
            'currency_id'      => $this->currency->id,
            'reason'           => 'delisted',
            'status'           => 'DONE',
            'pay_profit'       => true,
            'deduct_loss'      => $deductLoss,
            'price_source'     => 'live',
            'settlement_price' => '1.5',
        ]);
    }

    private function settleOpenTier(BotCurrencyCancellation $run, string $grossRevenue, string $netPnl): void
    {
        $sell = BotSellOrder::sole();
        $sell->forceFill([
            'status'                       => 'CANCELED',
            'cancel_reason'                => BotSellOrder::CANCEL_ADMIN_CURRENCY,
            'bot_currency_cancellation_id' => $run->id,
        ])->save();
        BotBuyExecution::query()->update(['status' => 'CLOSED']);
        BotOrder::query()->update(['status' => 'CANCELED']);

        BotTradeSettlement::forceCreate([
            'user_id'              => BotOrder::sole()->user_id,
            'bot_buy_execution_id' => $sell->bot_buy_execution_id,
            'bot_sell_order_id'    => $sell->id,
            'gross_revenue'        => $grossRevenue,
            'cost_basis'           => '20',
            'net_pnl'              => $netPnl,
            'settled_at'           => now(),
        ]);
    }

    private function pendingRun(\DateTimeInterface $createdAt): BotCurrencyCancellation
    {
        $run = BotCurrencyCancellation::create([
            'currency_id' => $this->currency->id,
            'reason'      => 'delisted',
            'status'      => 'PENDING',
        ]);
        $run->forceFill(['created_at' => $createdAt])->save();

        return $run->fresh();
    }

    private function jobPayload(int $id): string
    {
        $class = 'App\\Jobs\\Bot\\CancelCurrencyPositionsJob';

        return json_encode([
            'displayName' => $class,
            'data'        => [
                'commandName' => $class,
                'command'     => 'O:' . strlen($class) . ':"' . $class . '":2:{s:14:"cancellationId";i:' . $id . ';s:5:"queue";s:14:"bot-settlement";}',
            ],
        ]);
    }
}
