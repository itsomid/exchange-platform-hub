<?php

use App\Http\Controllers\External\V1\HDWallet\DepositWebhookController;
use App\Models\User;
use App\Services\Wallet\CheckWalletService;
use App\Services\Wallet\DTO\CheckWallet\CheckUserDepositRequestDTO;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The migrations that added these columns are not in the repo.
    if (! Schema::hasColumn('transactions', 'coin_price')) {
        Schema::table('transactions', fn (Blueprint $table) => $table->decimal('coin_price', 20, 8)->nullable());
    }
    if (! Schema::hasColumn('transactions', 'exchange_id')) {
        Schema::table('transactions', fn (Blueprint $table) => $table->unsignedBigInteger('exchange_id')->nullable());
    }

    Event::fake();
    Notification::fake();
    config(['hd-wallet.api_key' => 'test-key', 'hd-wallet.new_base_url' => 'http://wallet.test']);

    $currencyId = DB::table('currencies')->insertGetId(['name' => 'Tether', 'persian_name' => 'تتر', 'symbol' => 'USDT']);
    DB::table('currency_chains')->insert([
        'currency_id' => $currencyId, 'chain' => 'BSC', 'chain_name' => 'BSC', 'blockchain_name' => 'BINANCE',
        'min_deposit_amount' => 1, 'min_withdraw_amount' => 1, 'network_fee' => 1, 'deposit_enabled' => true,
    ]);

    $this->user = userWithBscAddress('0xNewAddress');
});

function userWithBscAddress(string $address): User
{
    $user = User::factory()->create();
    $walletId = DB::table('wallets')->insertGetId(['user_id' => $user->id, 'currency_symbol' => 'USDT', 'balance' => '0']);
    DB::table('wallet_chains')->insert(['wallet_id' => $walletId, 'currency_chain' => 'BSC', 'address' => $address]);

    return $user;
}

function usdtDepositTo(User $user, string $address): TestResponse
{
    return test()->withHeaders(['X-API-Key' => 'test-key'])->postJson(action([DepositWebhookController::class, 'notify']), [
        'type' => 'deposit', 'userId' => $user->id, 'network' => 'bnb', 'currency' => 'USDT',
        'amount' => '20', 'txHash' => '0xabc', 'toAddress' => $address,
    ]);
}

function usdtBalance(User $user): float
{
    return (float) DB::table('wallets')->where('user_id', $user->id)->value('balance');
}

it('credits a deposit to the current address of the user, whatever its letter case', function () {
    usdtDepositTo($this->user, '0xNEWaddress')->assertOk()->assertJson(['success' => true]);

    expect(usdtBalance($this->user))->toBe(20.0);
});

it('does not credit a deposit to an address that is not the current address of the user', function (string $address) {
    userWithBscAddress('0xOtherUser');

    // 200, because the wallet service repeats the call on every other status.
    usdtDepositTo($this->user, $address)->assertOk()->assertJson(['success' => false, 'rejected' => true]);

    expect(usdtBalance($this->user))->toBe(0.0)
        ->and(DB::table('deposits')->count())->toBe(0)
        ->and(DB::table('transactions')->count())->toBe(0);
})->with(['retired address' => '0xOldAddress', 'address of another user' => '0xOtherUser']);

it('does not credit a deposit when the user has no address yet', function () {
    DB::table('wallet_chains')->update(['address' => null]);

    usdtDepositTo($this->user, '0xOldAddress')->assertOk()->assertJson(['rejected' => true]);

    expect(usdtBalance($this->user))->toBe(0.0);
});

/** Refreshes the wallet while the wallet service lists these [hash, address, status] deposits. */
function refreshWithDeposits(User $user, array $deposits): void
{
    Http::fake(['wallet.test/api/deposits/user/*' => Http::response(['data' => [
        'userId' => (string) $user->id, 'network' => 'bnb', 'currency' => 'USDT',
        'deposits' => array_map(fn (array $deposit) => [
            'depositId' => $deposit[0], 'txHash' => $deposit[0], 'amount' => '20', 'status' => $deposit[2],
            'toAddress' => $deposit[1], 'createdAt' => now()->toIso8601String(),
        ], $deposits),
    ]])]);

    app(CheckWalletService::class)->checkUserDeposit(
        app(CheckUserDepositRequestDTO::class)->setUserId($user->id)->setCurrencySymbol('USDT')
    );
}

it('does not credit a deposit on refresh before it is confirmed', function (string $status) {
    refreshWithDeposits($this->user, [['0xnew', '0xNewAddress', $status]]);

    expect(DB::table('deposits')->count())->toBe(0)
        ->and(usdtBalance($this->user))->toBe(0.0);
})->with(['pending', 'confirming', 'failed']);

it('skips deposits to a retired address when the user refreshes the wallet', function () {
    refreshWithDeposits($this->user, [['0xold', '0xOldAddress', 'confirmed'], ['0xnew', '0xnewaddress', 'confirmed']]);

    expect(DB::table('deposits')->pluck('transaction_hash')->all())->toBe(['0xnew'])
        ->and(usdtBalance($this->user))->toBe(20.0);
});
