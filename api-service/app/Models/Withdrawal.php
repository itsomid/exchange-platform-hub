<?php

namespace App\Models;

use App\Enums\WithdrawalStatusEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;

/**
 * @property string               $amount
 * @property string               $currency_symbol
 * @property string               $currency_chain
 * @property WithdrawalStatusEnum $status
 * @property int                  $user_id
 */
class Withdrawal extends Model
{
    protected $fillable = [
        'user_id',
        'admin_id',
        'wallet_id',
        'currency_chain_id',
        'currency_symbol',
        'amount',
        'usdt_value',
        'network_fee',
        'exchange_fee',
        'hd_wallet_network_fee',
        'total_fee',
        'address',
        'transaction_hash',
        'status',
        'description',
        'remark',
        'confirmed_at',
        'job_failed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => WithdrawalStatusEnum::class,
            'confirmed_at' => 'datetime',
            'job_failed_at' => 'datetime',
        ];
    }

    protected $appends = ['explorer_address_url', 'explorer_tx_url'];

    public function currency()
    {
        return $this->belongsTo(Currency::class, 'currency_symbol', 'symbol');
    }

    public function currencyChain(): BelongsTo
    {
        return $this->belongsTo(CurrencyChain::class);
    }

    public function getExplorerAddressUrlAttribute()
    {
        if (! $this->address || ! $this->currencyChain?->explorer_address_url) {
            return null;
        }

        return str_replace('{address}', $this->address, $this->currencyChain->explorer_address_url);
    }

    public function getExplorerTxUrlAttribute()
    {
        if (! $this->transaction_hash || ! $this->currencyChain?->explorer_tx_url) {
            return null;
        }

        return str_replace('{hash}', $this->transaction_hash, $this->currencyChain->explorer_tx_url);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'currency_symbol', 'currency_symbol');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Record the failure in the "withdrawal-failures" log channel (hd-wallet.log + Sentry).
     * Call after `description` holds the failure reason.
     */
    public function logFailure(): void
    {
        Log::channel('withdrawal-failures')->error('Withdrawal failed: '.$this->description, [
            'withdrawal_id' => $this->id,
            'user_id' => $this->user_id,
            'status' => $this->status->value,
            'currency' => $this->currency_symbol,
            'network' => $this->currencyChain?->chain_name,
            'amount' => $this->amount,
        ]);
    }
}
