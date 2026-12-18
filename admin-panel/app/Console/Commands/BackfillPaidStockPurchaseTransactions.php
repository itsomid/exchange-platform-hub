<?php

namespace App\Console\Commands;

use App\Enums\StockTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Helpers\Math;
use App\Models\StockContract;
use App\Models\Transaction;
use App\Models\Wallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BackfillPaidStockPurchaseTransactions extends Command
{
    protected $signature = 'stock:backfill-purchase-transactions
                            {contract : Stock contract id or contract_number}
                            {--execute : Insert the missing purchase rows. Without this flag the command only previews}
                            {--force : Skip the confirmation prompt}';

    protected $description = 'Insert the user buy and exchange sell transactions for a paid stock contract, matching new admin purchases. Wallet balances are not changed.';

    public function handle(): int
    {
        $key = trim((string) $this->argument('contract'));
        $contract = $this->findContract($key);

        if (! $contract) {
            $this->error("قرارداد پیدا نشد: {$key}");

            return self::FAILURE;
        }

        $exchangeUserId = (int) config('bitexroom.user_id');
        if ($exchangeUserId < 1) {
            $this->error('BITEXROOM_USER_ID / config(bitexroom.user_id) is missing or invalid.');

            return self::FAILURE;
        }

        if ($contract->stock?->type === StockTypeEnum::GIFT) {
            $this->error('این دستور فقط برای سهام عادی و همکار است. قرارداد هدیه تراکنش خرید ندارد.');

            return self::FAILURE;
        }

        $userWallet = Wallet::query()
            ->where('user_id', $contract->user_id)
            ->where('currency_symbol', 'USDT')
            ->first();
        $exchangeWallet = Wallet::query()
            ->where('user_id', $exchangeUserId)
            ->where('currency_symbol', 'USDT')
            ->first();

        if (! $userWallet) {
            $this->error('کیف پول USDT کاربر پیدا نشد.');

            return self::FAILURE;
        }

        if (! $exchangeWallet) {
            $this->error('کیف پول USDT صرافی پیدا نشد.');

            return self::FAILURE;
        }

        $userBuy = $this->userBuy($contract);
        $exchangeSell = $this->exchangeSell($contract, $exchangeUserId);
        $missingUserBuy = $userBuy === null;
        $missingExchangeSell = $exchangeSell === null;
        $description = 'خرید سهام توسط ادمین - شماره قرارداد: '.$contract->contract_number;
        $amount = (string) $contract->total_value;
        $at = $contract->created_at;
        $excludeIds = array_values(array_filter([$userBuy?->id, $exchangeSell?->id]));
        $userBalanceAt = $this->balanceAt($userWallet, $at, $excludeIds);
        $exchangeBalanceAt = $this->balanceAt($exchangeWallet, $at, $excludeIds);

        $this->line($this->option('execute')
            ? '<fg=red;options=bold>حالت: اجرا — تراکنش‌های ناقص ثبت می‌شوند</>'
            : '<fg=yellow;options=bold>حالت: پیش‌نمایش — چیزی ثبت نمی‌شود. برای اعمال --execute را اضافه کنید.</>');
        $this->newLine();

        $this->table(
            ['field', 'value'],
            [
                ['id', $contract->id],
                ['contract_number', $contract->contract_number],
                ['user', $contract->user_id.($contract->user?->username ? ' / '.$contract->user->username : '')],
                ['stock', ($contract->stock?->name ?? $contract->stock_id).' / '.($contract->stock?->type?->value ?? '—')],
                ['total_value', $amount],
                ['status', $contract->contract_status?->value ?? $contract->contract_status],
                ['contract_created_at', (string) $at],
                ['user_wallet_now', $userWallet->id.' / '.$userWallet->balance],
                ['user_balance_at_contract', $userBalanceAt],
                ['exchange_wallet_now', $exchangeWallet->id.' / '.$exchangeWallet->balance],
                ['exchange_balance_at_contract', $exchangeBalanceAt],
                ['insert_user_buy', $missingUserBuy ? 'yes' : 'already exists'],
                ['insert_exchange_sell', $missingExchangeSell ? 'yes' : 'already exists'],
                ['wallets', 'unchanged'],
            ]
        );

        if ($missingUserBuy || $missingExchangeSell) {
            $preview = [];
            if ($missingUserBuy) {
                $preview[] = [$contract->user_id, $userWallet->id, '-'.$amount, 'buy', $userBalanceAt, $description];
            }
            if ($missingExchangeSell) {
                $preview[] = [$exchangeUserId, $exchangeWallet->id, $amount, 'sell', $exchangeBalanceAt, $description];
            }
            $this->newLine();
            $this->info('تراکنش‌هایی که ثبت می‌شوند:');
            $this->table(['user_id', 'wallet_id', 'amount', 'type', 'balance_at_contract', 'description'], $preview);
        } else {
            $this->newLine();
            $this->info('تراکنش‌های خرید موجود:');
            $this->table(
                ['id', 'user_id', 'amount', 'type', 'stored_balance', 'balance_at_contract'],
                [
                    [$userBuy->id, $userBuy->user_id, $userBuy->amount, 'buy', $userBuy->balance, $userBalanceAt],
                    [$exchangeSell->id, $exchangeSell->user_id, $exchangeSell->amount, 'sell', $exchangeSell->balance, $exchangeBalanceAt],
                ]
            );
        }

        $this->comment('موجودی کیف پول تغییر نمی‌کند. موجودی ثبت‌شده روی تراکنش، موجودی همان کیف پول در تاریخ قرارداد است.');

        $needsBalanceFix = (! $missingUserBuy && Math::comp((string) $userBuy->balance, $userBalanceAt) !== 0)
            || (! $missingExchangeSell && Math::comp((string) $exchangeSell->balance, $exchangeBalanceAt) !== 0);

        if (! $missingUserBuy && ! $missingExchangeSell && ! $needsBalanceFix) {
            $this->info('هر دو تراکنش خرید از قبل موجود است و موجودی تاریخی درست است. کاری انجام نشد.');

            return self::SUCCESS;
        }

        if (! $this->option('execute')) {
            $this->newLine();
            $this->warn('برای اعمال: php artisan stock:backfill-purchase-transactions '.$contract->id.' --execute');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("تراکنش‌های خرید قرارداد {$contract->contract_number} ثبت یا اصلاح شوند؟ موجودی کیف پول تغییر نمی‌کند.")) {
            $this->info('لغو شد. هیچ ردیفی تغییر نکرد.');

            return self::SUCCESS;
        }

        $result = DB::transaction(function () use ($contract, $exchangeUserId, $description, $amount) {
            $locked = StockContract::query()->whereKey($contract->id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }

            $userWallet = Wallet::query()
                ->where('user_id', $locked->user_id)
                ->where('currency_symbol', 'USDT')
                ->lockForUpdate()
                ->first();
            $exchangeWallet = Wallet::query()
                ->where('user_id', $exchangeUserId)
                ->where('currency_symbol', 'USDT')
                ->lockForUpdate()
                ->first();

            $userBuy = $this->userBuy($locked);
            $exchangeSell = $this->exchangeSell($locked, $exchangeUserId);
            $excludeIds = array_values(array_filter([$userBuy?->id, $exchangeSell?->id]));
            $userBalanceAt = $this->balanceAt($userWallet, $locked->created_at, $excludeIds);
            $exchangeBalanceAt = $this->balanceAt($exchangeWallet, $locked->created_at, $excludeIds);

            $created = [];
            $updated = [];

            if ($userBuy === null) {
                $created[] = $this->insertTransaction([
                    'user_id' => $locked->user_id,
                    'wallet_id' => $userWallet->id,
                    'stock_contract_id' => $locked->id,
                    'amount' => '-'.$amount,
                    'balance' => $userBalanceAt,
                    'coin_price' => '1',
                    'type' => TransactionTypeEnum::BUY,
                    'subtype' => TransactionSubTypeEnum::STOCK,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => $description,
                ], $locked)->id;
            } elseif (Math::comp((string) $userBuy->balance, $userBalanceAt) !== 0) {
                $userBuy->balance = $userBalanceAt;
                $userBuy->save();
                $updated[] = $userBuy->id;
            }

            if ($exchangeSell === null) {
                $created[] = $this->insertTransaction([
                    'user_id' => $exchangeUserId,
                    'wallet_id' => $exchangeWallet->id,
                    'stock_contract_id' => $locked->id,
                    'amount' => $amount,
                    'balance' => $exchangeBalanceAt,
                    'coin_price' => '1',
                    'type' => TransactionTypeEnum::SELL,
                    'subtype' => TransactionSubTypeEnum::STOCK,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => $description,
                ], $locked)->id;
            } elseif (Math::comp((string) $exchangeSell->balance, $exchangeBalanceAt) !== 0) {
                $exchangeSell->balance = $exchangeBalanceAt;
                $exchangeSell->save();
                $updated[] = $exchangeSell->id;
            }

            return compact('created', 'updated');
        });

        if ($result === null) {
            $this->error('قرارداد هنگام ثبت پیدا نشد.');

            return self::FAILURE;
        }

        Log::info('stock:backfill-purchase-transactions wrote rows', [
            'contract_id' => $contract->id,
            'contract_number' => $contract->contract_number,
            'created' => $result['created'],
            'updated' => $result['updated'],
        ]);

        $this->info('انجام شد. قرارداد #'.$contract->id.' / '.$contract->contract_number);
        $this->info('تراکنش جدید: '.count($result['created']).(count($result['created']) ? ' ('.implode(', ', $result['created']).')' : ''));
        $this->info('موجودی اصلاح‌شده: '.count($result['updated']).(count($result['updated']) ? ' ('.implode(', ', $result['updated']).')' : ''));
        $this->comment('موجودی کیف پول تغییر نکرد.');

        return self::SUCCESS;
    }

    private function findContract(string $key): ?StockContract
    {
        $query = StockContract::query()->with(['user:id,username', 'stock:id,name,type']);

        if (ctype_digit($key)) {
            return $query->where(function ($inner) use ($key) {
                $inner->where('id', (int) $key)->orWhere('contract_number', $key);
            })->first();
        }

        return $query->where('contract_number', $key)->first();
    }

    private function userBuy(StockContract $contract): ?Transaction
    {
        return Transaction::query()
            ->where('user_id', $contract->user_id)
            ->where('type', TransactionTypeEnum::BUY)
            ->where('subtype', TransactionSubTypeEnum::STOCK)
            ->where(function ($query) use ($contract) {
                $query->where('stock_contract_id', $contract->id)
                    ->orWhere('description', 'like', '%'.$contract->contract_number.'%');
            })
            ->orderBy('id')
            ->first();
    }

    private function exchangeSell(StockContract $contract, int $exchangeUserId): ?Transaction
    {
        return Transaction::query()
            ->where('user_id', $exchangeUserId)
            ->where('type', TransactionTypeEnum::SELL)
            ->where('subtype', TransactionSubTypeEnum::STOCK)
            ->where(function ($query) use ($contract) {
                $query->where('stock_contract_id', $contract->id)
                    ->orWhere('description', 'like', '%'.$contract->contract_number.'%');
            })
            ->orderBy('id')
            ->first();
    }

    /**
     * Wallet balance immediately before `$at`. Transaction.balance is the pre-transaction balance.
     *
     * @param  list<int>  $excludeIds
     */
    private function balanceAt(Wallet $wallet, mixed $at, array $excludeIds = []): string
    {
        $next = Transaction::query()
            ->where('wallet_id', $wallet->id)
            ->where('status', TransactionStatusEnum::SUCCESS)
            ->when($excludeIds !== [], fn ($query) => $query->whereNotIn('id', $excludeIds))
            ->where('created_at', '>=', $at)
            ->whereNotNull('balance')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($next !== null && $next->balance !== null && $next->balance !== '') {
            return (string) $next->balance;
        }

        $previous = Transaction::query()
            ->where('wallet_id', $wallet->id)
            ->where('status', TransactionStatusEnum::SUCCESS)
            ->when($excludeIds !== [], fn ($query) => $query->whereNotIn('id', $excludeIds))
            ->where('created_at', '<', $at)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($previous !== null) {
            return Math::add((string) ($previous->balance ?? '0'), (string) $previous->amount);
        }

        return (string) $wallet->balance;
    }

    private function insertTransaction(array $attributes, StockContract $contract): Transaction
    {
        $transaction = new Transaction($attributes);
        $transaction->created_at = $contract->created_at;
        $transaction->updated_at = $contract->created_at;
        $transaction->save();

        return $transaction;
    }
}
