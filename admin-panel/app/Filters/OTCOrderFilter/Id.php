<?php

namespace App\Filters\OTCOrderFilter;

use App\Filters\FilterContract;

class Id implements FilterContract
{
    protected $query;

    public function __construct($query)
    {
        $this->query = $query;
    }

    public function handle($value = null): void
    {
        if (! is_null($value) && $value !== '') {
            $this->query->where('otc_orders.id', $value);
        }
    }
}
