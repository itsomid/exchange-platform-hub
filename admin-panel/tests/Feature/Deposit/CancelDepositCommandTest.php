<?php

namespace Tests\Feature\Deposit;

use App\Enums\CurrencyChainEnum;
use App\Enums\DepositStatusEnum;
use App\Enums\DepositTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Helpers\Math;
use App\Models\Currency;
use App\Models\CurrencyChain;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CancelDepositCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_does_not_change_the_deposit(): void
    {
        [$deposit, $wallet, $transaction] = $this->confirmedDeposit();

        $this->artisan('deposits:cancel', ['deposit' => $deposit->id])
            ->assertSuccessful();

        $this->assertSame(DepositStatusEnum::CONFIRMED, $deposit->fresh()->status);
        $this->assertSame(0, Math::comp($wallet->fresh()->balance, '100'));
        $this->assertNull($transaction->fresh()->deleted_at);
        $this->assertSame('hash-keep', $deposit->fresh()->transaction_hash);
    }

    public function test_execute_deducts_balance_cancels_deposit_and_soft_deletes_its_transactions(): void
    {
        [$deposit, $wallet, $transaction, $other] = $this->confirmedDeposit();

        $this->artisan('deposits:cancel', ['deposit' => $deposit->id, '--execute' => true])
            ->assertSuccessful();

        $deposit->refresh();
        $this->assertSame(DepositStatusEnum::CANCELLED, $deposit->status);
        $this->assertSame('hash-keep', $deposit->transaction_hash);
        $this->assertSame(0, Math::comp($wallet->fresh()->balance, '90'));
        $this->assertSoftDeleted('transactions', ['id' => $transaction->id]);
        $this->assertNull($other->fresh()->deleted_at);
        $this->assertTrue(
            Deposit::query()->where('transaction_hash', 'hash-keep')->exists()
        );
    }

    public function test_execute_with_skip_balance_leaves_the_wallet_unchanged(): void
    {
        [$deposit, $wallet, $transaction] = $this->confirmedDeposit();

        $this->artisan('deposits:cancel', [
            'deposit' => $deposit->id,
            '--execute' => true,
            '--skip-balance' => true,
        ])->assertSuccessful();

        $this->assertSame(DepositStatusEnum::CANCELLED, $deposit->fresh()->status);
        $this->assertSame(0, Math::comp($wallet->fresh()->balance, '100'));
        $this->assertSoftDeleted('transactions', ['id' => $transaction->id]);
    }

    public function test_insufficient_balance_changes_nothing(): void
    {
        [$deposit, $wallet, $transaction] = $this->confirmedDeposit(balance: '5', amount: '10');

        $this->artisan('deposits:cancel', ['deposit' => $deposit->id, '--execute' => true])
            ->assertFailed();

        $this->assertSame(DepositStatusEnum::CONFIRMED, $deposit->fresh()->status);
        $this->assertSame(0, Math::comp($wallet->fresh()->balance, '5'));
        $this->assertNull($transaction->fresh()->deleted_at);
    }

    public function test_a_deposit_that_is_not_confirmed_is_rejected(): void
    {
        [$deposit] = $this->confirmedDeposit(status: DepositStatusEnum::TOO_SMALL);

        $this->artisan('deposits:cancel', ['deposit' => $deposit->id, '--execute' => true])
            ->assertFailed();

        $this->assertSame(DepositStatusEnum::TOO_SMALL, $deposit->fresh()->status);
    }

    /**
     * @return array{0: Deposit, 1: Wallet, 2: Transaction, 3: Transaction}
     */
    private function confirmedDeposit(
        string $balance = '100',
        string $amount = '10',
        DepositStatusEnum $status = DepositStatusEnum::CONFIRMED,
    ): array {
        $user = User::factory()->create();
        $currency = Currency::query()->create([
            'name' => 'Tether',
            'persian_name' => 'تتر',
            'symbol' => 'USDT',
        ]);
        $chain = CurrencyChain::query()->create([
            'currency_id' => $currency->id,
            'chain' => CurrencyChainEnum::TRC20,
            'chain_name' => 'TRON (TRC20)',
            'blockchain_name' => 'TRON',
            'min_deposit_amount' => '1',
            'min_withdraw_amount' => '1',
            'network_fee' => '1',
        ]);
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency_symbol' => 'USDT',
            'balance' => $balance,
        ]);
        $deposit = Deposit::query()->create([
            'user_id' => $user->id,
            'currency_symbol' => 'USDT',
            'currency_chain_id' => $chain->id,
            'amount' => $amount,
            'usdt_value' => $amount,
            'address' => 'TAddr',
            'transaction_hash' => 'hash-keep',
            'status' => $status,
            'type' => DepositTypeEnum::USER_INITIATED,
            'confirmed_at' => now(),
        ]);
        $transaction = Transaction::query()->create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'deposit_id' => $deposit->id,
            'amount' => $amount,
            'balance' => $balance,
            'type' => TransactionTypeEnum::DEPOSIT,
            'subtype' => TransactionSubTypeEnum::USER_INITIATED,
            'status' => TransactionStatusEnum::SUCCESS,
        ]);
        $other = Transaction::query()->create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'amount' => '1',
            'balance' => $balance,
            'type' => TransactionTypeEnum::DEPOSIT,
            'subtype' => TransactionSubTypeEnum::USER_INITIATED,
            'status' => TransactionStatusEnum::SUCCESS,
        ]);

        return [$deposit, $wallet, $transaction, $other];
    }
}
