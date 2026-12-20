<?php

namespace App\Services\Exchanges\ExchangeData;

interface ExchangeDataInterface
{
    public function fetchHistory(string $market, string $period, int $limit): array;

    /** Closing price of the 1-minute candle that contains $at. */
    public function fetchPriceAt(string $market, \DateTimeInterface $at): string;

    public function fetchWithdrawalFee(string $currency): array;

    /**
     * @param  list<string>|null  $symbols  Pairs to load, e.g. BTCUSDT. Null loads the full catalog.
     */
    public function fetchMinTrade(?array $symbols = null): array;
}
