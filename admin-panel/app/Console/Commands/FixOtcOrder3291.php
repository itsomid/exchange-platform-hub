<?php

namespace App\Console\Commands;

use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Helpers\Math;
use App\Models\Transaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Repairs OTC order #3291 (user #730 sold 0.00059786 BTC on 2026-03-31).
 *
 * Withdrawal #3985 (20.59058050 USDT, 2026-03-29) was sent but never deducted from
 * the user's balance. The user bought 0.00030761 BTC with it (order #3290) and sold
 * it together with their own 0.00029025 BTC in order #3291. The wallet balance was
 * later corrected by hand, and the order plus the user's two transactions were
 * rewritten to 0.00029025 BTC, while the exchange's rows kept the real trade.
 *
 * This puts the real trade back and books what the hand correction took on top of
 * the withdrawal (0.08502774 USDT: the profit made with the undeducted balance) as
 * its own transaction. Wallet balances are already right and are not touched.
 */
class FixOtcOrder3291 extends Command
{
    protected $signature = 'otc:fix-order-3291
        {--execute : Write the changes (default: preview only, nothing is written)}';

    protected $description = 'Restore the real amounts of OTC order #3291 and book the balance correction as its own transaction';

    private const ORDER = 3291;
    private const USER = 730;
    private const BTC_WALLET = 1376;
    private const USDT_WALLET = 866;

    /** [table, id, [column => [current value, real value]]] */
    private const EDITS = [
        ['otc_orders', self::ORDER, ['quantity' => ['0.00029025', '0.00059786']]],
        ['transactions', 33502, [
            'amount' => ['-0.00029025', '-0.00059786'],
            'balance' => ['0.00029025', '0.00059786'],
        ]],
        ['transactions', 33503, ['amount' => ['19.33483440', '40.01044264']]],
    ];

    // Balance the user really had after the sale: 40.01044264 received - 20.50108316 spent in order #3290.
    private const CORRECTION_BALANCE = '19.50935948';

    // What is left once withdrawal #4013 (19.42433174) is taken from it.
    private const CORRECTION_AMOUNT = '-0.08502774';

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
            $this->info('Order #3291 is already repaired. Nothing to do.');
        } elseif ($execute) {
            Log::warning('otc.fix_order_3291', ['edits' => self::EDITS, 'correction' => self::CORRECTION_AMOUNT]);
            $this->info('Committed.');
        } else {
            $this->warn('Preview only, nothing was written. To apply: php artisan otc:fix-order-3291 --execute');
        }

        return self::SUCCESS;
    }

    /** Returns false when the repair was applied earlier. */
    private function repair(bool $execute): bool
    {
        $correctionExists = $this->correctionQuery()->exists();
        if ($this->rowsHold(1) && $correctionExists) {
            return false;
        }
        if (! $this->rowsHold(0) || $correctionExists) {
            throw new \RuntimeException('Order #3291 or its transactions are not in the expected state');
        }

        $exported = DB::table('transactions')->whereIn('id', [33502, 33503])->whereNotNull('journal_entry_number')->exists();
        if ($exported) {
            throw new \RuntimeException('Transactions #33502/#33503 are already in accounting and need reversal entries, not edits');
        }

        $this->showChanges();
        $this->checkLedgers();

        if ($execute) {
            $this->apply();
        }

        return true;
    }

    /** Do all rows hold their current (0) or their real (1) values? */
    private function rowsHold(int $side): bool
    {
        foreach (self::EDITS as [$table, $id, $columns]) {
            $row = DB::table($table)->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first()
                ?? throw new \RuntimeException("{$table} #{$id} not found");

            if ((int) $row->user_id !== self::USER) {
                throw new \RuntimeException("{$table} #{$id} does not belong to user #".self::USER);
            }
            foreach ($columns as $column => $values) {
                if (Math::comp($row->{$column}, $values[$side]) !== 0) {
                    return false;
                }
            }
        }

        return true;
    }

    private function showChanges(): void
    {
        $rows = [];
        foreach (self::EDITS as [$table, $id, $columns]) {
            foreach ($columns as $column => [$from, $to]) {
                $rows[] = ["{$table} #{$id}", $column, $from, $to];
            }
        }
        $rows[] = ['transactions (new)', 'amount', '-', self::CORRECTION_AMOUNT.' USDT'];

        $this->table(['Row', 'Column', 'Now', 'After'], $rows);
    }

    /** After the repair each wallet's transactions must add up to its balance. */
    private function checkLedgers(): void
    {
        [$btcNow, $btcReal] = self::EDITS[1][2]['amount'];
        [$usdtNow, $usdtReal] = self::EDITS[2][2]['amount'];
        $btcDelta = Math::sub($btcReal, $btcNow);
        $usdtDelta = Math::add(Math::sub($usdtReal, $usdtNow), self::CORRECTION_AMOUNT);

        $rows = [];
        $balanced = true;
        foreach ([self::BTC_WALLET => $btcDelta, self::USDT_WALLET => $usdtDelta] as $walletId => $delta) {
            $wallet = DB::table('wallets')->where('id', $walletId)->where('user_id', self::USER)->lockForUpdate()->first()
                ?? throw new \RuntimeException("Wallet #{$walletId} of user #".self::USER.' not found');

            $now = DB::table('transactions')->where('wallet_id', $walletId)->whereNull('deleted_at')->pluck('amount')
                ->reduce(fn (string $sum, $amount) => Math::add($sum, $amount), '0');
            $after = Math::add($now, $delta);

            $balanced = $balanced && Math::comp($after, $wallet->balance) === 0;
            $rows[] = ["#{$walletId} {$wallet->currency_symbol}", $wallet->balance, bcadd($now, '0', 8), bcadd($after, '0', 8)];
        }

        $this->table(['Wallet', 'Balance (unchanged)', 'Sum of transactions now', 'Sum after'], $rows);

        if (! $balanced) {
            throw new \RuntimeException('The transactions would still not add up to the wallet balance');
        }
    }

    private function apply(): void
    {
        foreach (self::EDITS as [$table, $id, $columns]) {
            DB::table($table)->where('id', $id)->update(
                array_map(fn (array $values) => $values[1], $columns) + ['updated_at' => now()]
            );
        }

        $correction = new Transaction([
            'user_id' => self::USER,
            'wallet_id' => self::USDT_WALLET,
            'otc_order_id' => self::ORDER,
            'amount' => self::CORRECTION_AMOUNT,
            'balance' => self::CORRECTION_BALANCE,
            'coin_price' => '1',
            'type' => TransactionTypeEnum::WITHDRAWAL,
            'subtype' => TransactionSubTypeEnum::MANUAL_ADMIN,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => 'اصلاح موجودی مربوط به معامله سریع #3291',
            'admin_description' => 'For withdrawal #3985 - balance adjustment (OTC #3290, #3291)',
        ]);
        // Dated with the sale: the balance was corrected before withdrawal #4013.
        $correction->created_at = '2026-03-31 18:52:00';
        $correction->save();
    }

    private function correctionQuery()
    {
        return DB::table('transactions')
            ->where('otc_order_id', self::ORDER)
            ->where('wallet_id', self::USDT_WALLET)
            ->where('subtype', TransactionSubTypeEnum::MANUAL_ADMIN->value)
            ->whereNull('deleted_at');
    }
}
