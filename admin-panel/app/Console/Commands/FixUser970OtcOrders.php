<?php

namespace App\Console\Commands;

use App\Helpers\Math;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Repairs the user's side of OTC orders #1775, #1776 and #1779 (user #970, 2025-10-04).
 *
 * A spot sell order (#36) left the user with twice their BTC: 0.03260748 instead of
 * 0.01630374. They traded all of it in these three orders. Admin #12 settled it on
 * 2025-10-14 (-1952.02369 USDT #17404, +0.01630380 BTC #17407), and the user's rows
 * were rewritten by hand to half the trade, while the orders and the exchange's rows
 * kept the real amounts.
 *
 * This puts the real amounts back, with the balance snapshots that follow from them.
 * The settlement is already booked, so no correction transaction is needed, and the
 * wallet balances are right and are not touched.
 */
class FixUser970OtcOrders extends Command
{
    protected $signature = 'otc:fix-user-970-orders
        {--execute : Write the changes (default: preview only, nothing is written)}';

    protected $description = 'Restore the real amounts of user #970 in OTC orders #1775, #1776 and #1779';

    private const USER = 970;
    private const BTC_WALLET = 2649;
    private const USDT_WALLET = 1157;

    /** transaction id => [wallet, [column => [current value, real value]]] */
    private const EDITS = [
        // order #1775: sell 0.03260748 BTC
        14995 => [self::BTC_WALLET, ['amount' => ['-0.01630374', '-0.03260748'], 'balance' => ['0.01630374', '0.03260748']]],
        14996 => [self::USDT_WALLET, ['amount' => ['1971.13405143', '3939.11428837']]],
        // order #1776: buy 0.03249779 BTC
        15000 => [self::BTC_WALLET, ['amount' => ['0.01627498', '0.03249779']]],
        15001 => [self::USDT_WALLET, ['amount' => ['-1971.13405143', '-3939.10003486'], 'balance' => ['1971.13405143', '3939.12119349']]],
        // order #1779: sell 0.03249779 BTC
        15028 => [self::BTC_WALLET, ['amount' => ['-0.01627498', '-0.03249779'], 'balance' => ['0.01627498', '0.03249779']]],
        15029 => [self::USDT_WALLET, ['amount' => ['1965.49136507', '3921.54253513'], 'balance' => ['0.00000000', '0.02115863']]],
        // admin settlement: only its balance snapshot followed the rewritten rows
        17404 => [self::USDT_WALLET, ['balance' => ['1965.49136507', '3921.56369376']]],
    ];

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');

        try {
            $done = DB::transaction(fn () => $this->repair($execute));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage().' — nothing was changed.');

            return self::FAILURE;
        }

        if (! $done) {
            $this->info('Orders #1775, #1776 and #1779 are already repaired. Nothing to do.');
        } elseif ($execute) {
            Log::warning('otc.fix_user_970_orders', ['edits' => self::EDITS]);
            $this->info('Committed.');
        } else {
            $this->warn('Preview only, nothing was written. To apply: php artisan otc:fix-user-970-orders --execute');
        }

        return self::SUCCESS;
    }

    /** Returns false when the repair was applied earlier. */
    private function repair(bool $execute): bool
    {
        $transactions = DB::table('transactions')->whereIn('id', array_keys(self::EDITS))->where('user_id', self::USER)
            ->whereNull('deleted_at')->lockForUpdate()->get()->keyBy('id');

        if ($this->rowsHold($transactions, 1)) {
            return false;
        }
        if (! $this->rowsHold($transactions, 0)) {
            throw new \RuntimeException('The transactions are not in the expected state');
        }
        if ($transactions->whereNotNull('journal_entry_number')->isNotEmpty()) {
            throw new \RuntimeException('Some transactions are already in accounting and need reversal entries, not edits');
        }

        $this->showChanges($transactions);
        $this->checkLedgers();

        if ($execute) {
            foreach (self::EDITS as $id => [, $columns]) {
                DB::table('transactions')->where('id', $id)->update(
                    array_map(fn (array $values) => $values[1], $columns) + ['updated_at' => now()]
                );
            }
        }

        return true;
    }

    /** Do all rows hold their current (0) or their real (1) values? */
    private function rowsHold($transactions, int $side): bool
    {
        foreach (self::EDITS as $id => [$walletId, $columns]) {
            $row = $transactions[$id] ?? throw new \RuntimeException("Transaction #{$id} of user #".self::USER.' not found');

            if ((int) $row->wallet_id !== $walletId) {
                throw new \RuntimeException("Transaction #{$id} does not belong to wallet #{$walletId}");
            }
            foreach ($columns as $column => $values) {
                if (Math::comp($row->{$column}, $values[$side]) !== 0) {
                    return false;
                }
            }
        }

        return true;
    }

    private function showChanges($transactions): void
    {
        $rows = [];
        foreach (self::EDITS as $id => [$walletId, $columns]) {
            foreach ($columns as $column => [$from, $to]) {
                $rows[] = [$transactions[$id]->otc_order_id ?? '-', $id, $walletId === self::BTC_WALLET ? 'BTC' : 'USDT', $column, $from, $to];
            }
        }

        $this->table(['Order', 'Transaction', 'Coin', 'Column', 'Now', 'After'], $rows);
    }

    /** After the repair each wallet's transactions must add up to its balance. */
    private function checkLedgers(): void
    {
        $rows = [];
        $balanced = true;
        foreach ([self::BTC_WALLET, self::USDT_WALLET] as $walletId) {
            $wallet = DB::table('wallets')->where('id', $walletId)->where('user_id', self::USER)->lockForUpdate()->first()
                ?? throw new \RuntimeException("Wallet #{$walletId} of user #".self::USER.' not found');

            $now = DB::table('transactions')->where('wallet_id', $walletId)->whereNull('deleted_at')->pluck('amount')
                ->reduce(fn (string $sum, $amount) => Math::add($sum, $amount), '0');

            $after = $now;
            foreach (self::EDITS as [$editWalletId, $columns]) {
                if ($editWalletId === $walletId && isset($columns['amount'])) {
                    $after = Math::add($after, Math::sub($columns['amount'][1], $columns['amount'][0]));
                }
            }

            $balanced = $balanced && Math::comp($after, $wallet->balance) === 0;
            $rows[] = ["#{$walletId} {$wallet->currency_symbol}", $wallet->balance, bcadd($now, '0', 8), bcadd($after, '0', 8)];
        }

        $this->table(['Wallet', 'Balance (unchanged)', 'Sum of transactions now', 'Sum after'], $rows);

        if (! $balanced) {
            throw new \RuntimeException('The transactions would still not add up to the wallet balance');
        }
    }
}
