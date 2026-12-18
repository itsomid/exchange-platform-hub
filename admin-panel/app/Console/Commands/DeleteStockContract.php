<?php

namespace App\Console\Commands;

use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Models\StockContract;
use App\Models\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeleteStockContract extends Command
{
    protected $signature = 'stock:delete-contract
                            {contract : Stock contract id or contract_number}
                            {--execute : Delete the contract and related transactions. Without this flag the command only previews}
                            {--force : Skip the confirmation prompt}';

    protected $description = 'Permanently delete one stock contract and its related transactions. Wallet balances and stock quantity are not changed.';

    public function handle(): int
    {
        $key = trim((string) $this->argument('contract'));
        $contract = $this->findContract($key);

        if (! $contract) {
            $this->error("قرارداد پیدا نشد: {$key}");

            return self::FAILURE;
        }

        $transactions = $this->relatedTransactions($contract);
        $hasPurchase = $this->hasUserPurchase($contract, $transactions);

        $this->line($this->option('execute')
            ? '<fg=red;options=bold>حالت: اجرا — قرارداد و تراکنش‌های مربوط حذف می‌شوند</>'
            : '<fg=yellow;options=bold>حالت: پیش‌نمایش — چیزی حذف نمی‌شود. برای اعمال --execute را اضافه کنید.</>');
        $this->newLine();

        $this->table(
            ['field', 'value'],
            [
                ['id', $contract->id],
                ['contract_number', $contract->contract_number],
                ['user', $contract->user_id.($contract->user?->username ? ' / '.$contract->user->username : '')],
                ['stock', ($contract->stock?->name ?? $contract->stock_id).' / '.($contract->stock?->type?->value ?? '—')],
                ['amount', $contract->amount],
                ['total_value', $contract->total_value],
                ['status', $contract->contract_status?->value ?? $contract->contract_status],
                ['deleted_at', $contract->deleted_at ?? '—'],
                ['user_purchase_tx', $hasPurchase ? 'yes' : 'NO'],
                ['related_transactions', $transactions->count()],
                ['wallets', 'unchanged'],
                ['stock_quantity', 'unchanged'],
            ]
        );

        if (! $hasPurchase) {
            $this->warn('این قرارداد تراکنش خرید سهام کاربر ندارد.');
        }

        if ($transactions->isNotEmpty()) {
            $this->newLine();
            $this->info('تراکنش‌هایی که حذف می‌شوند:');
            $this->table(
                ['id', 'user_id', 'amount', 'type', 'subtype', 'stock_contract_id', 'description'],
                $transactions->map(fn (Transaction $tx) => [
                    $tx->id,
                    $tx->user_id,
                    $tx->amount,
                    $tx->type?->value ?? $tx->type,
                    $tx->subtype?->value ?? $tx->subtype,
                    $tx->stock_contract_id ?? 'null',
                    $tx->description,
                ])->all()
            );
        } else {
            $this->info('تراکنش مرتبطی پیدا نشد.');
        }

        $this->comment('موجودی کیف پول و available_quantity سهام تغییر نمی‌کند.');

        if (! $this->option('execute')) {
            $this->newLine();
            $this->warn('برای اعمال: php artisan stock:delete-contract '.$contract->id.' --execute');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("قرارداد {$contract->contract_number} و {$transactions->count()} تراکنش برای همیشه حذف شوند؟")) {
            $this->info('لغو شد. هیچ ردیفی حذف نشد.');

            return self::SUCCESS;
        }

        $deleted = DB::transaction(function () use ($contract) {
            $locked = StockContract::withTrashed()->whereKey($contract->id)->lockForUpdate()->first();
            if (! $locked) {
                return null;
            }

            $transactions = $this->relatedTransactions($locked);
            $transactionIds = $transactions->pluck('id')->all();

            foreach ($transactions as $transaction) {
                $transaction->forceDelete();
            }

            $locked->forceDelete();

            return [
                'contract_id' => $locked->id,
                'contract_number' => $locked->contract_number,
                'transaction_ids' => $transactionIds,
            ];
        });

        if ($deleted === null) {
            $this->error('قرارداد هنگام حذف پیدا نشد.');

            return self::FAILURE;
        }

        Log::info('stock:delete-contract deleted contract and transactions', $deleted);

        $this->info('حذف شد. قرارداد #'.$deleted['contract_id'].' / '.$deleted['contract_number']);
        $this->info('تراکنش حذف‌شده: '.count($deleted['transaction_ids']));
        $this->comment('موجودی کیف پول تغییر نکرد.');

        return self::SUCCESS;
    }

    private function findContract(string $key): ?StockContract
    {
        $query = StockContract::withTrashed()->with(['user:id,username', 'stock:id,name,type']);

        if (ctype_digit($key)) {
            return $query->where(function ($inner) use ($key) {
                $inner->where('id', (int) $key)->orWhere('contract_number', $key);
            })->first();
        }

        return $query->where('contract_number', $key)->first();
    }

    /**
     * @return Collection<int, Transaction>
     */
    private function relatedTransactions(StockContract $contract): Collection
    {
        return Transaction::withTrashed()
            ->where(function ($query) use ($contract) {
                $query->where('stock_contract_id', $contract->id)
                    ->orWhere('description', 'like', '%'.$contract->contract_number.'%');
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    private function hasUserPurchase(StockContract $contract, Collection $transactions): bool
    {
        return $transactions->contains(function (Transaction $tx) use ($contract) {
            return $tx->deleted_at === null
                && (int) $tx->user_id === (int) $contract->user_id
                && $tx->type === TransactionTypeEnum::BUY
                && $tx->subtype === TransactionSubTypeEnum::STOCK;
        });
    }
}
