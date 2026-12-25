<?php

namespace Tests\Feature\Wallet;

use App\Enums\CurrencyChainEnum;
use App\Exceptions\V1\Wallet\InternalWalletHasProblemException;
use App\Http\Middleware\CheckUserActivation;
use App\Jobs\RefreshHotWalletAddressesJob;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\CurrencyChain;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletChain;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RefreshHotWalletAddressesTest extends TestCase
{
    use RefreshDatabase;

    private const BUTTON = 'به‌روزرسانی آدرس‌های هات‌ولت';

    private User $exchange;

    private WalletChain $hotBsc;

    private WalletChain $hotTron;

    private WalletChain $customerBsc;

    protected function setUp(): void
    {
        parent::setUp();

        config(['hd-wallet.api_key' => 'test-key', 'hd-wallet.new_base_url' => 'http://wallet.test']);

        $currency = Currency::factory()->create(['symbol' => 'USDT']);
        foreach ([[CurrencyChainEnum::BSC, 'BINANCE'], [CurrencyChainEnum::TRC20, 'TRON']] as [$chain, $blockchain]) {
            CurrencyChain::query()->create([
                'currency_id' => $currency->id, 'chain' => $chain, 'chain_name' => $chain->chain_name(),
                'blockchain_name' => $blockchain, 'min_deposit_amount' => 1, 'min_withdraw_amount' => 1, 'network_fee' => 1,
            ]);
        }

        $this->withoutMiddleware([CheckUserActivation::class]);
        $this->exchange = User::factory()->create();
        config(['bitexroom.user_id' => $this->exchange->id]);
        $this->hotBsc = $this->storedAddress($this->exchange, CurrencyChainEnum::BSC, 'old-bnb');
        $this->hotTron = $this->storedAddress($this->exchange, CurrencyChainEnum::TRC20, 'old-tron');
        $this->customerBsc = $this->storedAddress(User::factory()->create(), CurrencyChainEnum::BSC, 'customer-bnb');
    }

    public function test_generating_an_address_replaces_the_stored_one(): void
    {
        $this->fakeWalletService();

        $address = app(WalletService::class)->generateAddress($this->hotBsc->wallet->user_id, 'USDT', 'BSC');

        $this->assertSame('new-bnb', $address);
        $this->assertSame('new-bnb', $this->hotBsc->fresh()->address);
    }

    public function test_a_failing_wallet_service_leaves_the_stored_address_alone_and_reports_the_error(): void
    {
        $this->fakeWalletService(failing: ['bnb']);

        try {
            app(WalletService::class)->generateAddress($this->hotBsc->wallet->user_id, 'USDT', 'BSC');
            $this->fail('The stored address was returned although the wallet service failed.');
        } catch (InternalWalletHasProblemException) {
            $this->assertSame('old-bnb', $this->hotBsc->fresh()->address);
        }
    }

    public function test_the_job_refreshes_only_the_hot_wallet_addresses(): void
    {
        $this->fakeWalletService();

        RefreshHotWalletAddressesJob::start();

        $this->assertAddresses('new-bnb', 'new-tron');
        $this->openReport($this->exchange)->assertOk()->assertSee('همهٔ 2 آدرس از سرویس کیف پول گرفته شد');
    }

    public function test_the_job_carries_on_after_a_failure_and_names_the_failed_address(): void
    {
        $this->fakeWalletService(failing: ['bnb']);

        RefreshHotWalletAddressesJob::start();

        $this->assertAddresses('old-bnb', 'new-tron');
        $this->openReport($this->exchange)->assertOk()->assertSee('USDT (BSC)')->assertDontSee('USDT (TRC20)');
    }

    public function test_the_button_puts_the_job_on_the_queue_and_is_disabled_while_it_runs(): void
    {
        Queue::fake();

        $this->openReport($this->exchange)->assertSee(self::BUTTON)->assertDontSee('در حال گرفتن آدرس‌ها');
        $this->as($this->admin(['wallet']))->post(route('admin.wallet.refresh-hot-wallet-addresses'))->assertRedirect();

        Queue::assertPushedOn('hd-wallet-sync', RefreshHotWalletAddressesJob::class);
        $this->openReport($this->exchange)->assertSee('در حال گرفتن آدرس‌ها');
        $this->assertAddresses('old-bnb', 'old-tron');
    }

    public function test_the_button_is_only_on_the_report_of_the_exchange_user(): void
    {
        $this->openReport($this->customerBsc->wallet->user)->assertOk()->assertDontSee(self::BUTTON);
    }

    public function test_the_refresh_needs_the_wallet_permission(): void
    {
        Queue::fake();
        $admin = $this->admin(['user.inquiry']);

        $this->as($admin)->get(route('admin.inquiry.user-details', $this->exchange))->assertOk()->assertDontSee(self::BUTTON);
        $this->as($admin)->post(route('admin.wallet.refresh-hot-wallet-addresses'))->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_no_page_lets_an_admin_type_a_wallet_address(): void
    {
        $this->assertFalse(Route::has('admin.wallet.update-chain-address'));
        $this->assertFalse(Route::has('admin.wallet.create-chain-address'));

        foreach (['otc_buy_fee', 'otc_sell_fee', 'spot_maker_fee', 'spot_taker_fee', 'referral_profit_status', 'referral_profit_percentage',
            'referral_usage_limit_count', 'exchange_withdrawal_period_time', 'exchange_withdrawal_period_buy', 'exchange_withdrawal_type',
            'exchange_withdrawal_status', 'order_matching_enabled', 'spot_trading_enabled', 'otc_trading_enabled', 'withdrawal_enabled', 'deposit_enabled'] as $key) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['name' => $key, 'value' => '1', 'type' => 'string']);
        }

        $admin = $this->admin(['wallet', 'setting.int.index']);
        $this->as($admin)->get(route('admin.internal.setting.index'))->assertOk()->assertDontSee('name="address"', false);
        $this->as($admin)->get(route('admin.wallet.detail', ['user' => $this->exchange, 'wallet' => $this->hotBsc->wallet, 'type' => 'deposit']))
            ->assertOk()->assertDontSee('name="address"', false)->assertSee('old-bnb');
    }

    private function openReport(User $user): TestResponse
    {
        return $this->as($this->admin(['user.inquiry', 'wallet']))->get(route('admin.inquiry.user-details', $user));
    }

    private function admin(array $permissions): Admin
    {
        $admin = Admin::factory()->create();
        $admin->setAttribute('avatar', null);
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'admin');
        }

        return $admin->givePermissionTo($permissions);
    }

    private function as(Admin $admin): static
    {
        return $this->actingAs($admin, 'admin')->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function assertAddresses(string $bsc, string $tron): void
    {
        $this->assertSame(
            [$bsc, $tron, 'customer-bnb'],
            [$this->hotBsc->fresh()->address, $this->hotTron->fresh()->address, $this->customerBsc->fresh()->address],
        );
    }

    private function storedAddress(User $user, CurrencyChainEnum $chain, string $address): WalletChain
    {
        $wallet = Wallet::query()->firstOrCreate(['user_id' => $user->id, 'currency_symbol' => 'USDT'], ['balance' => 0]);

        return WalletChain::query()->create(['wallet_id' => $wallet->id, 'currency_chain' => $chain->value, 'address' => $address]);
    }

    /** Answers every address request with "new-<network>", except for the failing networks. */
    private function fakeWalletService(array $failing = []): void
    {
        Http::fake(['wallet.test/api/addresses/generate' => fn (Request $request) => in_array($request['network'], $failing, true)
            ? Http::response('down', 500)
            : Http::response(['data' => [
                'userId' => $request['userId'], 'network' => $request['network'], 'currencySymbol' => $request['currencySymbol'],
                'address' => 'new-'.$request['network'], 'addressIndex' => 1, 'derivationPath' => 'm/0', 'isActive' => true,
                'createdAt' => now()->toIso8601String(),
            ]])]);
    }
}
