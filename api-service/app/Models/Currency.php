<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string     $max_auto_withdraw_amount
 * @property Collection $chains
 * @property int        $price_precision
 * @property int        $amount_precision
 * @property string     $symbol
 * @property string     $name
 * @property bool       $inter_transfer_enabled
 */
class Currency extends Model
{
    protected $fillable = [];

    public function baseMarket(): HasOne
    {
        return $this->hasOne(Market::class, 'base_currency', 'symbol');
    }

    public function getExchangePriceAttribute()
    {
        return $this->baseMarket && $this->baseMarket->exchangePrice
            ? $this->baseMarket->exchangePrice->price
            : 1; // Default to 1 if no exchange rate is found
    }

    /** exchangePrice without the fallback: null when the currency has no price yet. */
    public function realExchangePrice(): ?string
    {
        return $this->symbol === 'USDT' || $this->baseMarket?->exchangePrice?->price > 0
            ? (string) $this->exchangePrice
            : null;
    }

    public function chains(): HasMany
    {
        return $this->hasMany(CurrencyChain::class);
    }

    public function spotBotSetting(): HasOne
    {
        return $this->hasOne(SpotBotSetting::class);
    }
}
