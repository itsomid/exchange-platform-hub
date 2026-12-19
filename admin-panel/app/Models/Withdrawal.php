<?php

namespace App\Models;

use App\Enums\TransactionTypeEnum;
use App\Enums\WithdrawalStatusEnum;
use App\Filters\Filterable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\HasApiTokens;

class Withdrawal extends Model
{
    use Filterable, HasApiTokens, Notifiable;

    public $filterNameSpace = 'App\Filters\WithdrawalFilter';

    protected $fillable = [
        'user_id', 'admin_id', 'wallet_id', 'currency_chain_id', 'currency_symbol', 'amount', 'total_fee','exchange_fee','network_fee','hd_wallet_network_fee','usdt_value', 'address', 'transaction_hash', 'status', 'description', 'confirmed_at', 'job_failed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => WithdrawalStatusEnum::class,
            'confirmed_at' => 'datetime',
            'job_failed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function admin()
    {
        return $this->belongsTo(Admin::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class, 'currency_symbol', 'symbol');
    }
    public function currencyChain()
    {
        return $this->belongsTo(CurrencyChain::class,'currency_chain_id');

    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'withdrawal_id');
    }
    public function transaction()
    {
        return $this->hasOne(Transaction::class, 'withdrawal_id');
    }

    public function feeTransaction()
    {
        return $this->hasOne(Transaction::class, 'withdrawal_id')->where('type', TransactionTypeEnum::FEE);
    }

    public function wallet()
    {
        return $this->hasOne(Wallet::class, 'user_id', 'user_id')
            ->where(function ($query) {
                $query->where('currency_symbol', $this->currency_symbol);
            });
    }

    // app/Models/Withdraw.php
    public function getExplorerAddressUrlAttribute()
    {
        if (!$this->address || !$this->currencyChain?->explorer_address_url) {
            return null;
        }

        return str_replace('{address}', $this->address, $this->currencyChain->explorer_address_url);
    }

    public function getExplorerTxUrlAttribute()
    {
        if (!$this->transaction_hash || !$this->currencyChain?->explorer_tx_url) {
            return null;
        }

        return str_replace('{hash}', $this->transaction_hash, $this->currencyChain->explorer_tx_url);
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
