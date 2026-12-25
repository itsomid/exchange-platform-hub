<?php

namespace App\Jobs;

use App\Services\Sweeper\CreateSweeperAccountingTransactionsService;
use App\Services\Sweeper\SyncSweeperTransactionsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Fetches new sweeps from the sweeper and records their accounting transactions, like the two buttons of the page. */
class SyncSweeperTransactionsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 1800;
    public $tries = 1;

    public function __construct()
    {
        $this->onQueue('hd-wallet-sync');
    }

    public function handle(SyncSweeperTransactionsService $sync, CreateSweeperAccountingTransactionsService $accounting): void
    {
        try {
            $sync->sync();
        } catch (Throwable $e) {
            // The sweeps that were saved can still be recorded; the next run fetches the rest
            Log::error('Sweeper transaction sync failed', ['message' => $e->getMessage()]);
        }

        $result = $accounting->createForPendingLogs();

        if ($result['failed'] > 0) {
            Log::warning('Some sweeps have no accounting transactions yet', $result);
        }
    }
}
