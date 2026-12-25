<?php

namespace App\Services\Sweeper;

use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Models\CurrencyChain;
use App\Models\SweeperTransactionLog;
use App\Models\Transaction;
use App\Repositories\Interfaces\ExchangeRepositoryInterface;
use App\Repositories\Interfaces\WalletRepositoryInterface;
use App\Services\Exchanges\ExchangeData\ExchangeDataFactory;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CreateSweeperAccountingTransactionsService
{
    /** @var array<string, string> Sweeps are sent in batches, so many share a coin and minute */
    private array $prices = [];

    public function __construct(
        private readonly WalletRepositoryInterface $walletRepository,
        private readonly ExchangeRepositoryInterface $exchangeRepository
    ) {
    }

    /**
     * @return array{status: string, message: string, withdrawal_transaction_id?: int, fee_transaction_id?: int}
     */
    public function createForLog(SweeperTransactionLog $log, ?int $adminId = null): array
    {
        if ($log->withdrawal_transaction_id && $log->fee_transaction_id) {
            return [
                'status' => 'skipped',
                'message' => 'تراکنش‌های این رکورد قبلاً ثبت شده است.',
                'withdrawal_transaction_id' => (int) $log->withdrawal_transaction_id,
                'fee_transaction_id' => (int) $log->fee_transaction_id,
            ];
        }

        $symbol = strtoupper((string) $log->symbol);
        if ($symbol === '') {
            throw new RuntimeException('نماد ارز برای این رکورد مشخص نیست.');
        }

        // Asked before the transaction, so the row is not locked while waiting for the exchange
        $feeSymbol = $this->resolveFeeSymbol($log->network, $symbol);
        $amountCoinPrice = $this->priceAtBroadcast($symbol, $log);
        $feeCoinPrice = $this->priceAtBroadcast($feeSymbol, $log);

        return DB::transaction(function () use ($log, $adminId, $symbol, $feeSymbol, $amountCoinPrice, $feeCoinPrice) {
            $locked = SweeperTransactionLog::query()
                ->whereKey($log->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->withdrawal_transaction_id && $locked->fee_transaction_id) {
                return [
                    'status' => 'skipped',
                    'message' => 'تراکنش‌های این رکورد قبلاً ثبت شده است.',
                    'withdrawal_transaction_id' => (int) $locked->withdrawal_transaction_id,
                    'fee_transaction_id' => (int) $locked->fee_transaction_id,
                ];
            }

            $exchangeUserId = (int) config('bitexroom.user_id', 1);
            $amount = $this->toDecimal($locked->amount);
            $feeAmount = $this->toDecimal($locked->fee);

            $amountWallet = $this->walletRepository->getExchangeWallet($symbol);
            if (!$amountWallet) {
                throw new RuntimeException("کیف پول صرافی برای نماد {$symbol} یافت نشد.");
            }

            $feeWallet = $feeSymbol === $symbol
                ? $amountWallet
                : $this->walletRepository->getExchangeWallet($feeSymbol);

            if (!$feeWallet) {
                throw new RuntimeException("کیف پول صرافی برای فی شبکه ({$feeSymbol}) یافت نشد.");
            }

            $txHash = $locked->tx_hash ?: '—';
            $network = $locked->network ?: '—';

            $withdrawalTx = Transaction::query()->create([
                'user_id' => $exchangeUserId,
                'admin_id' => $adminId,
                'wallet_id' => $amountWallet->id,
                'sweeper_tx_id' => $locked->id,
                'amount' => -abs($amount),
                'balance' => $amountWallet->balance,
                'coin_price' => $amountCoinPrice,
                'type' => TransactionTypeEnum::WITHDRAWAL,
                'subtype' => TransactionSubTypeEnum::SWEEPER,
                'status' => TransactionStatusEnum::SUCCESS,
                'description' => sprintf(
                    'برداشت سوئیپر | sweeper_tx_id=#%s',
                    $locked->id
                ),
                'admin_description' => 'Sweeper sweep accounting withdrawal',
                'notes' => json_encode([
                    'sweeper_transaction_log_id' => $locked->id,
                    'sweeper_id' => $locked->sweeper_id,
                    'tx_hash' => $locked->tx_hash,
                    'kind' => 'withdrawal',
                ], JSON_UNESCAPED_UNICODE),
            ]);

            $feeTx = Transaction::query()->create([
                'user_id' => $exchangeUserId,
                'admin_id' => $adminId,
                'wallet_id' => $feeWallet->id,
                'sweeper_tx_id' => $locked->id,
                'amount' => -abs($feeAmount),
                'balance' => $feeWallet->balance,
                'coin_price' => $feeCoinPrice,
                'type' => TransactionTypeEnum::FEE,
                'subtype' => TransactionSubTypeEnum::SWEEPER,
                'status' => TransactionStatusEnum::SUCCESS,
                'description' => sprintf(
                    'کارمزد برداشت سوئیپر | sweeper_tx_id=#%s',
                    $locked->id
                ),
                'admin_description' => 'Sweeper sweep accounting network fee',
                'notes' => json_encode([
                    'sweeper_transaction_log_id' => $locked->id,
                    'sweeper_id' => $locked->sweeper_id,
                    'tx_hash' => $locked->tx_hash,
                    'kind' => 'fee',
                    'fee_symbol' => $feeSymbol,
                ], JSON_UNESCAPED_UNICODE),
            ]);

            $locked->update([
                'withdrawal_transaction_id' => $withdrawalTx->id,
                'fee_transaction_id' => $feeTx->id,
                'transactions_created_at' => now(),
            ]);

            return [
                'status' => 'created',
                'message' => 'دو تراکنش (برداشت + فی) با موفقیت ثبت شد.',
                'withdrawal_transaction_id' => $withdrawalTx->id,
                'fee_transaction_id' => $feeTx->id,
            ];
        });
    }

    /**
     * @return array{created: int, skipped: int, failed: int, errors: array<int, array{id: int, message: string}>}
     */
    public function createForPendingLogs(?int $adminId = null): array
    {
        $created = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];

        $logs = SweeperTransactionLog::query()
            ->where(function ($query) {
                $query->whereNull('withdrawal_transaction_id')
                    ->orWhereNull('fee_transaction_id');
            })
            ->orderBy('id')
            ->get();

        foreach ($logs as $log) {
            try {
                $result = $this->createForLog($log, $adminId);
                if (($result['status'] ?? '') === 'created') {
                    $created++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $e) {
                $failed++;
                if (count($errors) < 20) {
                    $errors[] = [
                        'id' => $log->id,
                        'message' => $e->getMessage(),
                    ];
                }
            }
        }

        return compact('created', 'skipped', 'failed', 'errors');
    }

    /** USDT price of the coin in the minute the sweep was sent; the record stays pending when there is none. */
    private function priceAtBroadcast(string $symbol, SweeperTransactionLog $log): string
    {
        if ($symbol === 'USDT') {
            return '1';
        }

        // Not $log->broadcast_at: that column holds UTC but is read back as Tehran time, 3:30 off
        $broadcastAt = $log->raw_payload['broadcastAt'] ?? null;
        if (!$broadcastAt) {
            throw new RuntimeException('زمان ارسال این برداشت مشخص نیست.');
        }
        $broadcastAt = Carbon::parse($broadcastAt);

        $key = $symbol . $broadcastAt->format('YmdHi');
        if (isset($this->prices[$key])) {
            return $this->prices[$key];
        }

        $exchange = $this->exchangeRepository->getActiveExchange();
        if (!$exchange) {
            throw new RuntimeException('صرافی مرجع فعالی وجود ندارد.');
        }

        try {
            return $this->prices[$key] = ExchangeDataFactory::make($exchange->slug)->fetchPriceAt($symbol . 'USDT', $broadcastAt);
        } catch (\Throwable $e) {
            throw new RuntimeException("قیمت {$symbol} در لحظهٔ برداشت دریافت نشد: {$e->getMessage()}", previous: $e);
        }
    }

    private function resolveFeeSymbol(?string $network, string $fallbackSymbol): string
    {
        $nativeSymbol = $this->nativeSymbolForNetwork($network);
        if ($nativeSymbol) {
            return $nativeSymbol;
        }

        $blockchainName = $this->blockchainNameForNetwork($network);
        if ($blockchainName) {
            $baseChain = CurrencyChain::query()
                ->with('currency')
                ->where('blockchain_name', $blockchainName)
                ->where('is_base_coin', true)
                ->first();

            if ($baseChain?->currency?->symbol) {
                return strtoupper((string) $baseChain->currency->symbol);
            }
        }

        return $fallbackSymbol;
    }

    private function nativeSymbolForNetwork(?string $network): ?string
    {
        return match (strtolower((string) $network)) {
            'bitcoin' => 'BTC',
            'ethereum', 'optimism', 'arbitrum' => 'ETH',
            'bnb' => 'BNB',
            'tron' => 'TRX',
            'dogecoin' => 'DOGE',
            'polygon' => 'POL',
            'avalanche' => 'AVAX',
            'sonic' => 'S',
            'litecoin' => 'LTC',
            'dash' => 'DASH',
            default => null,
        };
    }

    private function blockchainNameForNetwork(?string $network): ?string
    {
        return match (strtolower((string) $network)) {
            'bitcoin' => 'BITCOIN',
            'ethereum' => 'ETHEREUM',
            'bnb' => 'BINANCE',
            'tron' => 'TRON',
            'dogecoin' => 'DOGECOIN',
            'polygon' => 'POLYGON',
            'arbitrum' => 'ARBITRUM',
            'optimism' => 'OPTIMISM',
            'avalanche' => 'AVALANCHE',
            'sonic' => 'SONIC',
            'litecoin' => 'LITECOIN',
            'dash' => 'DASH',
            default => null,
        };
    }

    private function toDecimal(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        return (float) $value;
    }

    private function formatAmount(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 8, '.', ''), '0'), '.') ?: '0';
    }
}
