<?php

namespace Tests\Feature\Stock;

use App\Enums\ApiRequestType;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Helpers\Math;
use App\Models\ApiSystem\ApiRequest;
use App\Models\ApiSystem\System;
use App\Models\Stock;
use App\Models\StockContract;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class BackfillExternalStockPurchaseTransactionsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * api_requests live on a second sqlite :memory: connection. Cache that PDO
     * with the default one, or each new application boots an empty database.
     *
     * @var array<int, string>
     */
    protected $connectionsToTransact = ['sqlite', 'api_system_db'];

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasColumn('transactions', 'coin_price')) {
            Schema::table('transactions', function ($table) {
                $table->decimal('coin_price', 20, 8)->nullable();
            });
        }
    }

    public function test_dry_run_does_not_write_transactions_or_change_balances(): void
    {
        [$contract, $wallet, $exchangeWallet] = $this->externalPurchase();

        $this->artisan('stock:backfill-external-purchase-transactions')
            ->expectsOutputToContain('Contracts to backfill: 1')
            ->expectsOutputToContain('Dry-run only')
            ->assertSuccessful();

        $this->assertSame(0, Transaction::query()->where('stock_contract_id', $contract->id)->count());
        $this->assertSame(0, Math::comp($wallet->fresh()->balance, '50'));
        $this->assertSame(0, Math::comp($exchangeWallet->fresh()->balance, '1000'));
    }

    public function test_execute_inserts_the_ledger_pair_without_changing_wallets_and_is_idempotent(): void
    {
        [$contract, $wallet, $exchangeWallet] = $this->externalPurchase();
        $untouched = $this->contractFor($wallet->user, 'SH-LOCAL-1', '10.0000');

        $this->artisan('stock:backfill-external-purchase-transactions', [
            '--execute' => true,
            '--force' => true,
        ])->assertSuccessful();

        $rows = Transaction::query()->where('stock_contract_id', $contract->id)->orderBy('id')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(1, Transaction::query()->where('stock_contract_id', $untouched->id)->count());
        $this->assertSame(TransactionTypeEnum::REWARD, Transaction::query()->where('stock_contract_id', $untouched->id)->first()->type);

        $reward = $rows[0];

        $this->assertSame($wallet->user_id, $reward->user_id);
        $this->assertSame($wallet->id, $reward->wallet_id);
        $this->assertSame(TransactionTypeEnum::REWARD, $reward->type);
        $this->assertSame(TransactionSubTypeEnum::STOCK, $reward->subtype);
        $this->assertSameAmount($reward->amount, '0');
        $this->assertSame(0, Math::comp($reward->balance, '50'));
        $this->assertTrue($reward->created_at->equalTo($contract->created_at));
        $this->assertStringContainsString('سئو جتینگ', $reward->description);
        $this->assertStringNotContainsString('بدون تغییر موجودی کیف پول', $reward->description);

        $this->assertSame(0, Math::comp($wallet->fresh()->balance, '50'));
        $this->assertSame(0, Math::comp($exchangeWallet->fresh()->balance, '1000'));

        $this->artisan('stock:backfill-external-purchase-transactions', [
            '--execute' => true,
            '--force' => true,
        ])->expectsOutputToContain('Contracts to backfill: 0')
            ->assertSuccessful();

        $this->assertSame(1, Transaction::query()->where('stock_contract_id', $contract->id)->count());
    }

    public function test_execute_creates_a_zero_usdt_wallet_when_the_user_has_none(): void
    {
        [$contract] = $this->externalPurchase(withUserWallet: false);

        $this->artisan('stock:backfill-external-purchase-transactions', [
            '--execute' => true,
            '--force' => true,
        ])->expectsOutputToContain('USDT wallets that will be created at balance 0: 1')
            ->assertSuccessful();

        $wallet = Wallet::query()
            ->where('user_id', $contract->user_id)
            ->where('currency_symbol', 'USDT')
            ->first();

        $this->assertNotNull($wallet);
        $this->assertSame(0, Math::comp($wallet->balance, '0'));
        $this->assertSame(1, Transaction::query()->where('stock_contract_id', $contract->id)->count());
    }

    public function test_system_filter_and_non_completed_requests_are_left_alone(): void
    {
        [$contract] = $this->externalPurchase();
        $otherSystem = System::query()->create([
            'name' => 'سایر',
            'is_active' => true,
        ]);
        $otherUser = User::factory()->create();
        $otherContract = $this->contractFor($otherUser, 'SH-OTHER-1', '4.0000');
        $this->apiRequest($otherSystem, $otherContract, ApiRequestType::STOCK_PURCHASE, 'completed');
        $this->apiRequest(
            System::query()->where('name', 'سئو جتینگ')->first(),
            $contract,
            ApiRequestType::USER_CREDIT_INCREASE,
            'completed',
            modelId: null
        );

        $failed = $this->contractFor($contract->user, 'SH-FAILED-1', '3.0000');
        $this->apiRequest(
            System::query()->where('name', 'سئو جتینگ')->first(),
            $failed,
            ApiRequestType::STOCK_PURCHASE,
            'failed'
        );

        $this->artisan('stock:backfill-external-purchase-transactions', [
            '--system' => $otherSystem->id,
            '--execute' => true,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame(0, Transaction::query()->where('stock_contract_id', $contract->id)->count());
        $this->assertSame(1, Transaction::query()->where('stock_contract_id', $otherContract->id)->count());
        $this->assertSame(0, Transaction::query()->where('stock_contract_id', $failed->id)->count());
    }

    public function test_difference_stock_without_a_transaction_gets_one_reward_and_existing_rows_stay(): void
    {
        $user = User::factory()->create();
        $wallet = Wallet::query()->create([
            'user_id' => $user->id,
            'currency_symbol' => 'USDT',
            'balance' => '40',
        ]);
        $stock = Stock::query()->create([
            'name' => 'مابه التفاوت سئوجتینگ',
            'value' => '55.00',
            'initial_quantity' => '100',
            'available_quantity' => '100',
            'type' => 'gift',
            'cancellation_fee' => '0',
            'status' => 'active',
        ]);
        $missing = StockContract::query()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'contract_number' => 'SH-DIFF-1',
            'amount' => '0.3700',
            'total_value' => '20.3500',
            'contract_status' => 'active',
            'description' => 'ردیف 12',
        ]);
        $already = StockContract::query()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'contract_number' => 'SH-DIFF-2',
            'amount' => '1.0000',
            'total_value' => '55.0000',
            'contract_status' => 'active',
        ]);
        Transaction::query()->create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'stock_contract_id' => $already->id,
            'amount' => '-55',
            'balance' => '40',
            'coin_price' => '1',
            'type' => TransactionTypeEnum::BUY,
            'subtype' => TransactionSubTypeEnum::STOCK,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => 'existing',
        ]);

        $this->artisan('stock:backfill-external-purchase-transactions', [
            '--execute' => true,
            '--force' => true,
        ])->expectsOutputToContain('Gift contracts to backfill: 1')
            ->assertSuccessful();

        $reward = Transaction::query()->where('stock_contract_id', $missing->id)->get();
        $this->assertCount(1, $reward);
        $this->assertSame(TransactionTypeEnum::REWARD, $reward[0]->type);
        $this->assertSameAmount($reward[0]->amount, '0');
        $this->assertStringNotContainsString('API خارجی', $reward[0]->description);
        $this->assertSame(1, Transaction::query()->where('stock_contract_id', $already->id)->count());
        $this->assertSame(0, Math::comp($wallet->fresh()->balance, '40'));

        $this->artisan('stock:backfill-external-purchase-transactions', [
            '--execute' => true,
            '--force' => true,
        ])->expectsOutputToContain('Gift contracts to backfill: 0')
            ->assertSuccessful();

        $this->assertSame(1, Transaction::query()->where('stock_contract_id', $missing->id)->count());
    }

    private function assertSameAmount(mixed $actual, string $expected): void
    {
        $this->assertSame(0, bccomp(sprintf('%.8F', $actual), bcadd($expected, '0', 8), 8));
    }

    /**
     * @return array{0: StockContract, 1: ?Wallet, 2: Wallet}
     */
    private function externalPurchase(bool $withUserWallet = true): array
    {
        $exchange = User::factory()->create();
        config(['bitexroom.user_id' => $exchange->id]);
        $exchangeWallet = Wallet::query()->create([
            'user_id' => $exchange->id,
            'currency_symbol' => 'USDT',
            'balance' => '1000',
        ]);

        $user = User::factory()->create();
        $wallet = null;
        if ($withUserWallet) {
            $wallet = Wallet::query()->create([
                'user_id' => $user->id,
                'currency_symbol' => 'USDT',
                'balance' => '50',
            ]);
        }

        $system = System::query()->create([
            'name' => 'سئو جتینگ',
            'is_active' => true,
        ]);
        $contract = $this->contractFor($user, 'SH-EXT-1', '6.3000');
        $contract->forceFill([
            'created_at' => '2025-12-05 20:56:24',
            'updated_at' => '2025-12-05 20:56:24',
        ])->save();
        $this->apiRequest($system, $contract, ApiRequestType::STOCK_PURCHASE, 'completed');

        return [$contract->fresh(), $wallet, $exchangeWallet];
    }

    private function contractFor(User $user, string $number, string $totalValue): StockContract
    {
        $stock = Stock::query()->create([
            'name' => 'سهام سئوجتینگ',
            'value' => '105.00',
            'initial_quantity' => '100',
            'available_quantity' => '100',
            'type' => 'gift',
            'cancellation_fee' => '0',
            'status' => 'active',
        ]);

        return StockContract::query()->create([
            'user_id' => $user->id,
            'stock_id' => $stock->id,
            'contract_number' => $number,
            'amount' => '0.0600',
            'total_value' => $totalValue,
            'contract_status' => 'active',
            'description' => '[External API] Stock purchase for user',
        ]);
    }

    private function apiRequest(
        System $system,
        StockContract $contract,
        ApiRequestType $type,
        string $status,
        mixed $modelId = false,
    ): void {
        $request = new ApiRequest;
        $request->setIncrementing(false);
        $request->id = (string) Str::uuid();
        $request->system_id = $system->id;
        $request->user_id = $contract->user_id;
        $request->type = $type;
        $request->model_type = $modelId === null ? null : StockContract::class;
        $request->model_id = $modelId === null ? null : ($modelId === false ? $contract->id : $modelId);
        $request->status = $status;
        $request->save();
    }
}
