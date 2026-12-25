<?php

namespace Tests\Feature\Wallet;

use App\Enums\CurrencyChainEnum;
use App\Models\Currency;
use App\Models\CurrencyChain;
use App\Models\Deposit;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletChain;
use App\Services\Wallet\CheckWalletService;
use App\Services\Wallet\DTO\CheckWallet\CheckUserDepositRequestDTO;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DepositAddressOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Wallet $wallet;

    private WalletChain $walletChain;

    protected function setUp(): void
    {
        parent::setUp();

        // The migration that added this column is not in the repo.
        if (! Schema::hasColumn('transactions', 'coin_price')) {
            Schema::table('transactions', function (Blueprint $table) {
                $table->decimal('coin_price', 20, 8)->nullable();
            });
        }

        Event::fake();
        config(['hd-wallet.api_key' => 'test-key', 'hd-wallet.new_base_url' => 'http://wallet.test']);

        $currency = Currency::factory()->create(['symbol' => 'USDT']);
        CurrencyChain::query()->create([
            'currency_id' => $currency->id, 'chain' => CurrencyChainEnum::BSC, 'chain_name' => 'BSC (BEP20)',
            'blockchain_name' => 'BINANCE', 'min_deposit_amount' => 1, 'min_withdraw_amount' => 1, 'network_fee' => 1,
        ]);
        $this->user = User::factory()->create();
        $this->wallet = Wallet::query()->create(['user_id' => $this->user->id, 'currency_symbol' => 'USDT', 'balance' => 0]);
        $this->walletChain = WalletChain::query()->create([
            'wallet_id' => $this->wallet->id, 'currency_chain' => CurrencyChainEnum::BSC->value, 'address' => '0xNewAddress',
        ]);

        $deposit = fn (string $hash, string $address, string $status) => [
            'depositId' => $hash, 'txHash' => $hash, 'amount' => '20', 'status' => $status,
            'toAddress' => $address, 'createdAt' => now()->toIso8601String(),
        ];
        Http::fake(['wallet.test/api/deposits/user/*' => Http::response(['data' => [
            'userId' => (string) $this->user->id, 'network' => 'bnb', 'currency' => 'USDT',
            'deposits' => [
                $deposit('0xold', '0xOldAddress', 'confirmed'),
                $deposit('0xpending', '0xNewAddress', 'pending'),
                $deposit('0xconfirming', '0xNewAddress', 'confirming'),
                $deposit('0xnew', '0xnewaddress', 'confirmed'),
            ],
        ]])]);
    }

    public function test_wallet_refresh_credits_only_confirmed_deposits_to_the_current_address(): void
    {
        app(CheckWalletService::class)->checkUserDeposit(
            app(CheckUserDepositRequestDTO::class)->setUserId($this->user->id)->setCurrencySymbol('USDT')
        );

        $this->assertOnlyTheRightDepositIsCredited();
    }

    public function test_chain_refresh_credits_only_confirmed_deposits_to_the_current_address(): void
    {
        app(CheckWalletService::class)->checkUserDepositByChain($this->user->id, $this->walletChain->id);

        $this->assertOnlyTheRightDepositIsCredited();
    }

    private function assertOnlyTheRightDepositIsCredited(): void
    {
        $this->assertSame(['0xnew'], Deposit::query()->pluck('transaction_hash')->all());
        $this->assertSame(20.0, (float) $this->wallet->fresh()->balance);
    }
}
