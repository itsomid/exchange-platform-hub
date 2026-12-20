<?php

namespace App\Console\Commands;

use App\Helpers\Math;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * transactions.balance is the wallet balance before the transaction, but until 2026-12-20
 * TransactionService::directWalletCredit() stored the balance after it. This takes the
 * amount back out of those rows.
 *
 * The old code described every row as "Direct wallet credit by admin #N". The fixed code
 * writes "Direct wallet deposit" / "Direct wallet withdrawal", and repaired rows get the
 * same text, so a row can never be repaired twice. Wallet balances are not touched.
 */
class FixDirectCreditBalances extends Command
{
    protected $signature = 'transactions:fix-direct-credit-balances
        {--execute : Write the changes (default: preview only, nothing is written)}';

    protected $description = 'Set the balance before the transaction on direct wallet credits that stored the balance after it';

    private const OLD = 'Direct wallet credit';

    public function handle(): int
    {
        $rows = $this->rows()->orderBy('id')->get(['id', 'type', 'amount', 'balance', 'wallet_id']);

        if ($rows->isEmpty()) {
            $this->info('All rows are already repaired. Nothing to do.');

            return self::SUCCESS;
        }

        $this->table(['Transaction', 'Type', 'Amount', 'Balance now', 'Balance after repair'], $rows->take(10)->map(
            fn ($row) => [$row->id, $row->type, $row->amount, $row->balance, bcadd(Math::sub($row->balance, $row->amount), '0', 8)]
        )->all());
        $this->line("{$rows->count()} transaction(s) in {$rows->unique('wallet_id')->count()} wallet(s), #{$rows->min('id')} to #{$rows->max('id')} (first 10 shown).");

        if (! $this->option('execute')) {
            $this->warn('Preview only, nothing was written. To apply: php artisan transactions:fix-direct-credit-balances --execute');

            return self::SUCCESS;
        }

        $updated = DB::transaction(function () {
            $updated = 0;
            foreach (['deposit', 'withdrawal'] as $type) {
                $updated += $this->rows()->where('type', $type)->update([
                    'balance' => DB::raw('balance - amount'),
                    'description' => DB::raw("REPLACE(description, '".self::OLD."', 'Direct wallet {$type}')"),
                    'updated_at' => now(),
                ]);
            }

            return $updated;
        });

        Log::warning('transactions.fix_direct_credit_balances', ['updated' => $updated, 'ids' => $rows->pluck('id')->all()]);
        $this->info("Committed {$updated} transaction(s).");

        return self::SUCCESS;
    }

    private function rows()
    {
        return DB::table('transactions')->where('description', 'like', self::OLD.' by admin #%');
    }
}
