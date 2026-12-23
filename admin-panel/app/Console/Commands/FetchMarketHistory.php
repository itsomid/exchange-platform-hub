<?php

namespace App\Console\Commands;

use App\Models\Market;
use App\Models\MarketHistory;
use App\Repositories\ExchangeRepository;
use App\Services\Exchanges\ExchangeData\ExchangeDataFactory;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class FetchMarketHistory extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'fetch:market-history';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch market history data from the exchange';

    public function __construct(
        protected ExchangeRepository $exchangeRepository
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $period = '5m';
        // Last 3 candles: refill a missed slot and refresh the still-open candle.
        $limit = 3;

        $activeExchange = $this->exchangeRepository->getActiveExchange();
        if (!$activeExchange) {
            $this->warn('No active exchange found.');
            return;
        }

        $exchange = ExchangeDataFactory::make($activeExchange->slug);
        $markets = Market::query()->where('is_active', true)->where('price_update_enabled', true)->get();
        foreach ($markets as $market) {
            $symbol = $market->base_currency . $market->quote_currency;
            try {
                $candles = $exchange->fetchHistory($symbol, $period, $limit);
            } catch (Throwable $e) {
                $this->warn("Skipped {$symbol}: {$e->getMessage()}");
                Log::warning("Market history skipped for {$symbol}: {$e->getMessage()}");
                continue;
            }

            $saved = false;
            foreach ($candles as $candle) {
                if ($this->saveMarketHistory($market, $candle)) {
                    $saved = true;
                }
            }

            if ($saved) {
                $this->info('Market history for ' . $market->base_currency . ' fetched successfully.');
            }
        }

        // Keep the last 30 days, plus one extra day so the oldest day is not cut off mid-candle.
        MarketHistory::query()->where('timestamp', '<', now()->subDays(31))->delete();

    }

    /**
     * @param Market $market
     * @param array $candle
     * @return bool
     */
    public function saveMarketHistory(Market $market, array $candle): bool
    {
        try {
            $timestamp = Carbon::createFromTimestamp((int) $candle['timestamp']);

            MarketHistory::query()->updateOrCreate(
                [
                    'market_id' => $market->id,
                    'timestamp' => $timestamp,
                ],
                [
                    'open' => $candle['open'],
                    'high' => $candle['high'],
                    'low' => $candle['low'],
                    'close' => $candle['close'],
                    'volume' => $candle['volume'],
                ]
            );

            return true;
        } catch (Throwable $e) {
            report($e);
        }

        return false;
    }
}
