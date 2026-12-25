<?php

use App\Infrastructure\HDWallet\DTO\HDDeposit\GetDepositListsRequestDTO;
use App\Infrastructure\HDWalletNew\Exceptions\HDWalletNewServerError;
use App\Infrastructure\HDWalletNew\HDWalletFacade;
use App\Models\User;
use App\Services\Wallet\DTO\Wallet\GenerateAddressRequestDTO;
use App\Services\Wallet\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['hd-wallet.new_base_url' => 'http://wallet.test', 'hd-wallet.api_key' => 'test-key']);

    $this->user = User::factory()->create();
    $currencyId = DB::table('currencies')->insertGetId(['name' => 'Tether', 'persian_name' => 'تتر', 'symbol' => 'USDT']);
    DB::table('currency_chains')->insert([
        'currency_id' => $currencyId, 'chain' => 'TRC20', 'chain_name' => 'TRON', 'blockchain_name' => 'TRON',
        'min_deposit_amount' => 1, 'min_withdraw_amount' => 1, 'network_fee' => 1,
    ]);
    $walletId = DB::table('wallets')->insertGetId(['user_id' => $this->user->id, 'currency_symbol' => 'USDT', 'balance' => '0']);
    DB::table('wallet_chains')->insert(['wallet_id' => $walletId, 'currency_chain' => 'TRC20', 'address' => 'TOldAddress']);
});

function generateUsdtAddress(User $user): string
{
    return app(WalletService::class)->generateAddress(
        (new GenerateAddressRequestDTO)->setUserId($user->id)->setCurrency('USDT')->setChainSymbol('TRC20')
    )->getAddress();
}

it('replaces a stored address with the one the wallet service returns', function () {
    Http::fake(['wallet.test/api/addresses/generate' => Http::response(['data' => [
        'userId' => (string) $this->user->id, 'network' => 'tron', 'currencySymbol' => 'USDT', 'address' => 'TNewAddress',
        'addressIndex' => $this->user->id, 'derivationPath' => "m/44'/195'/0'/0/1", 'isActive' => true, 'createdAt' => now()->toIso8601String(),
    ]])]);

    expect(generateUsdtAddress($this->user))->toBe('TNewAddress')
        ->and(DB::table('wallet_chains')->sole()->address)->toBe('TNewAddress');
});

it('fails instead of handing out the stored address when the wallet service is down', function () {
    Http::fake(['wallet.test/*' => Http::response('down', 500)]);

    generateUsdtAddress($this->user);
})->throws(HDWalletNewServerError::class);

it('returns no deposits for an address nobody owns', function () {
    Http::fake();

    $deposits = app(HDWalletFacade::class)->getDepositLists(
        app(GetDepositListsRequestDTO::class)->setWalletAddress('TUnknown')->setCurrencySymbol('USDT')->setBlockchain('TRON')
    );

    expect($deposits)->toBe([]);
    Http::assertNothingSent();
});
