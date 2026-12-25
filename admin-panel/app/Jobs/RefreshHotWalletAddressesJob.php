<?php

namespace App\Jobs;

use App\Repositories\WalletRepository;
use App\Services\Wallet\WalletService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches the address of every hot wallet (the wallets of the exchange user) from the HD wallet service.
 * The report page of the exchange user shows the outcome.
 */
class RefreshHotWalletAddressesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const STATUS_CACHE_KEY = 'hot_wallet_addresses_refresh';

    public $timeout = 1800;
    public $tries = 1;

    public function __construct()
    {
        $this->onQueue('hd-wallet-sync');
    }

    public static function start(): void
    {
        Cache::put(self::STATUS_CACHE_KEY, ['state' => 'running'], 1800);

        self::dispatch();
    }

    public function handle(WalletRepository $walletRepository, WalletService $walletService): void
    {
        $walletChains = $walletRepository->getExchangeAllWalletChains();
        $failed = [];

        foreach ($walletChains as $walletChain) {
            $wallet = $walletChain->wallet;

            try {
                $walletService->generateAddress($wallet->user_id, $wallet->currency_symbol, $walletChain->currency_chain);
            } catch (Throwable $exception) {
                $failed[] = "{$wallet->currency_symbol} ({$walletChain->currency_chain})";
                Log::channel('hd-wallet')->error('Hot wallet address refresh failed', [
                    'currency' => $wallet->currency_symbol,
                    'chain' => $walletChain->currency_chain,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $this->saveOutcome(['state' => 'done', 'total' => $walletChains->count(), 'failed' => $failed]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->saveOutcome(['state' => 'crashed']);
    }

    private function saveOutcome(array $status): void
    {
        Cache::put(self::STATUS_CACHE_KEY, $status, now()->addDay());
    }
}
