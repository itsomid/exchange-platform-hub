<?php

namespace Tests\Feature\Wallet;

use App\Enums\CurrencyChainEnum;
use App\Http\Middleware\CheckUserActivation;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\CurrencyChain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class EstimateGasFundingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([CheckUserActivation::class]);
        Http::preventStrayRequests();
    }

    #[DataProvider('nodePricedChains')]
    public function test_networks_are_priced_from_their_own_node(CurrencyChainEnum $chain, int $chainId, string $coin, string $cost = '0.0026', string $total = '0.0052'): void
    {
        // 20 gwei
        Http::fake(['api.etherscan.io/*' => Http::response(['jsonrpc' => '2.0', 'id' => 73, 'result' => '0x4a817c800'])]);

        $this->estimate($chain)
            ->assertOk()
            ->assertJsonPath('data.nativeSymbol', $coin)
            ->assertJsonPath('data.costPerAddress', $cost)
            ->assertJsonPath('data.totalCostNative', $total)
            ->assertJsonPath('data.allLevels', []);

        Http::assertSent(fn (Request $request) => $request['chainid'] == $chainId && $request['action'] === 'eth_gasPrice');
    }

    public static function nodePricedChains(): array
    {
        return [
            'ethereum' => [CurrencyChainEnum::ERC20, 1, 'ETH', '0.0039', '0.0078'],
            'polygon' => [CurrencyChainEnum::POLYGON, 137, 'POL'],
            'arbitrum' => [CurrencyChainEnum::ARBITRUM, 42161, 'ETH'],
            'optimism' => [CurrencyChainEnum::OPTIMISM, 10, 'ETH'],
            'avalanche' => [CurrencyChainEnum::AVALANCHE, 43114, 'AVAX'],
            'sonic' => [CurrencyChainEnum::SONIC, 146, 'S'],
        ];
    }

    public function test_bsc_asks_the_gas_oracle_of_its_own_chain(): void
    {
        Http::fake(['api.etherscan.io/*' => Http::response(['status' => '1', 'result' => [
            'SafeGasPrice' => '0.05', 'ProposeGasPrice' => '0.06', 'FastGasPrice' => '0.07',
        ]])]);

        $this->estimate(CurrencyChainEnum::BSC)
            ->assertOk()
            ->assertJsonPath('data.nativeSymbol', 'BNB')
            ->assertJsonPath('data.allLevels.SafeGasPrice.costPerAddress', '0.00000325');

        Http::assertSent(fn (Request $request) => $request['chainid'] == 56 && $request['action'] === 'gasoracle');
    }

    public function test_an_etherscan_error_is_not_turned_into_an_amount(): void
    {
        Http::fake(['api.etherscan.io/*' => Http::response(['status' => '0', 'message' => 'NOTOK', 'result' => 'Max rate limit reached'])]);

        $response = $this->estimate(CurrencyChainEnum::AVALANCHE)->assertStatus(500);

        $this->assertStringContainsString('Max rate limit reached', $response->json('error'));
    }

    public function test_networks_without_gas_funding_are_rejected(): void
    {
        $this->estimate(CurrencyChainEnum::BTC)->assertStatus(400);
    }

    private function estimate(CurrencyChainEnum $chain): TestResponse
    {
        $currency = Currency::factory()->create(['symbol' => 'USDT']);
        $currencyChain = CurrencyChain::query()->create([
            'currency_id' => $currency->id, 'chain' => $chain, 'chain_name' => $chain->chain_name(),
            'blockchain_name' => $chain->value, 'min_deposit_amount' => 1, 'min_withdraw_amount' => 1, 'network_fee' => 1,
        ]);

        $admin = Admin::factory()->create()->refresh();
        Permission::findOrCreate('hd_wallet', 'admin');
        $admin->givePermissionTo('hd_wallet');

        return $this->actingAs($admin, 'admin')
            ->withSession(['auth.password_confirmed_at' => time()])
            ->postJson(route('admin.hd-wallet.estimate-gas-funding'), [
                'currency_chain_id' => $currencyChain->id,
                'indices_count' => 2,
            ]);
    }
}
