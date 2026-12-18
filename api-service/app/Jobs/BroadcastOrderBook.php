<?php

namespace App\Jobs;

use App\Events\OrderBookUpdated;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Responsibilities (English):
 * - Queue Order Book broadcasts per market; updates that arrive while one is still
 *   waiting in the queue collapse into it.
 * - The unique lock is released when the job starts, so an update that lands while
 *   the snapshot is being sent queues a new broadcast instead of being lost.
 * - Generate per-market unique key with `uniqueId()` and use Redis via `uniqueVia()`
 *   to guarantee cross-worker/server uniqueness.
 * - On execution, dispatch `OrderBookUpdated` to publish the latest snapshot
 *   on channel `order-book.{marketId}`.
 * Notes:
 * - The spot bot rewrites the book every few seconds, so its endpoints skip the queue with
 *   `Bus::dispatchAfterResponse()`, which neither writes to `jobs` nor takes the unique lock.
 * - This job does not build the broadcast payload; the event constructs it to keep concerns separated.
 */
class BroadcastOrderBook implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $marketId;

    /**
     * Longest time (seconds) a waiting job may hold off other broadcasts of its market.
     */
    public int $uniqueFor = 1;

    /**
     * A retry would only send a book that newer broadcasts already replaced.
     */
    public int $tries = 1;

    public function __construct(int $marketId)
    {
        $this->marketId = $marketId;
        $this->onQueue('api-broadcast');
    }

    public function uniqueId(): string
    {
        return 'broadcast-orderbook-market-' . $this->marketId;
    }

    /**
     * Use Redis for the unique lock to work reliably across workers.
     */
    public function uniqueVia()
    {
        return Cache::driver('redis');
    }

    public function handle(): void
    {
        // Dispatch a single broadcast carrying the latest snapshot
        event(new OrderBookUpdated($this->marketId));
    }
}
