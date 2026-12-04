<?php

namespace App\Http\Controllers\Accounting\V1;

use App\Http\Resources\Accounting\V1\StockResource;
use App\Models\Stock;

class StockController
{
    public function index()
    {
        $stocks = Stock::query()
            ->orderBy('id')
            ->get();

        return StockResource::collection($stocks);
    }
}
