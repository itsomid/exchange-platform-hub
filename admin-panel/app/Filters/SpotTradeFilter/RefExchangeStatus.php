<?php

namespace App\Filters\SpotTradeFilter;

use App\Filters\FilterContract;

/** Reference-exchange status; accepts one status or a comma-separated list (e.g. "pending,failed"). */
class RefExchangeStatus implements FilterContract
{
    protected $query;

    public function __construct($query)
    {
        $this->query = $query;
    }

    public function handle($value = null): void
    {
        if (is_null($value) || $value === '') {
            return;
        }

        $this->query->whereIn('spot_trades.ref_exchange_sell_status', array_map('trim', explode(',', $value)));
    }
}
