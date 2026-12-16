<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Releases the balance that finished spot orders left locked.
 *
 * From 2026-06-26 (commit e1415903) until the fix in api-service's
 * WalletRepository::decreaseLockedBalance(), every release was cut to the currency's
 * amount_precision (2 decimals for USDT): an order that locked 3.86802390 USDT gave
 * back 3.86 and the rest stayed in wallets.locked_balance with no lock record behind it.
 *
 * For each wallet this compares:
 *   extra     — locked_balance minus its active locks (open orders, pending
 *               withdrawals, admin blocks)
 *   explained — what its finished orders failed to release, replayed from their
 *               trades and lock records
 * and releases the extra only when it is fully explained. Anything else is listed for
 * manual review and left untouched, so running the command again is safe.
 *
 * Deploy the api-service fix first, otherwise new orders keep leaving dust.
 */
class FixSpotLockedBalanceDust extends Command
{
    protected $signature = 'spot:fix-locked-dust
        {--execute : Release the dust (default: dry-run that changes nothing)}';

    protected $description = 'Release the wallet balance that finished spot orders left locked';

    private const SCALE = 8;
    private const SINCE = '2026-06-26 00:00:00';

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $this->line($execute
            ? '<fg=red;options=bold>Mode: EXECUTE — locked balances will be changed.</>'
            : '<fg=yellow;options=bold>Mode: DRY-RUN — nothing is changed. Add --execute to release.</>');

        $release = [];
        $review = [];
        $active = 0;
        $precisions = DB::table('currencies')->pluck('amount_precision', 'symbol');

        foreach (DB::table('wallets')->where('locked_balance', '>', 0)->orderBy('id')->get() as $wallet) {
            $extra = bcsub((string) $wallet->locked_balance, $this->activeLocks($wallet->id), self::SCALE);
            if (bccomp($extra, '0', self::SCALE) <= 0) {
                continue;
            }

            // api-service saves the wallet before the lock record: a wallet touched just
            // now may hold a live lock whose record is not written yet.
            if ($wallet->updated_at >= now()->subMinute()->toDateTimeString()) {
                $active++;

                continue;
            }

            $explained = $this->unreleased($wallet, (int) ($precisions[$wallet->currency_symbol] ?? self::SCALE));
            $row = [
                'wallet_id' => $wallet->id,
                'user_id' => $wallet->user_id,
                'currency' => $wallet->currency_symbol,
                'locked' => (string) $wallet->locked_balance,
                'extra' => $extra,
            ];

            if (bccomp($extra, $explained, self::SCALE) <= 0) {
                $release[] = $row + ['locked_after' => bcsub((string) $wallet->locked_balance, $extra, self::SCALE)];
            } else {
                $review[] = $row + ['explained' => $explained];
            }
        }

        $this->table(['Wallet', 'User', 'Currency', 'Locked', 'To release', 'Locked after'], $release);
        foreach (collect($release)->groupBy('currency') as $currency => $rows) {
            $total = $rows->reduce(fn (string $sum, array $row) => bcadd($sum, $row['extra'], self::SCALE), '0');
            $this->info("{$currency}: {$rows->count()} wallets, {$total} to release");
        }

        if ($review !== []) {
            $this->warn('Not explained by finished spot orders — left untouched, review manually:');
            $this->table(['Wallet', 'User', 'Currency', 'Locked', 'Extra', 'Explained'], $review);
        }
        if ($active > 0) {
            $this->warn("{$active} wallet(s) changed in the last minute were skipped; run again.");
        }

        return $execute && $release !== [] ? $this->release($release) : self::SUCCESS;
    }

    /** @param list<array<string,mixed>> $rows */
    private function release(array $rows): int
    {
        $path = sprintf('spot-locked-dust/%s.json', now()->format('Ymd_His'));
        if (! Storage::disk('local')->put($path, json_encode($rows, JSON_PRETTY_PRINT))) {
            $this->error("Could not write backup {$path} — nothing was changed.");

            return self::FAILURE;
        }

        $done = 0;
        foreach ($rows as $row) {
            // Only if the lock is still the one the decision was based on.
            $updated = DB::table('wallets')
                ->where('id', $row['wallet_id'])
                ->where('locked_balance', $row['locked'])
                ->update(['locked_balance' => $row['locked_after'], 'updated_at' => now()]);

            if ($updated === 1) {
                $done++;
                Log::warning('spot.fix_locked_dust', $row);
            } else {
                $this->warn("Wallet #{$row['wallet_id']} changed meanwhile, skipped; run again.");
            }
        }

        $this->info("Released {$done} wallet(s). Backup: ".Storage::disk('local')->path($path));

        return self::SUCCESS;
    }

    /** Sum of the wallet's locks that are still backed by a lock record. */
    private function activeLocks(int $walletId): string
    {
        $locks = DB::table('locked_balance_details')->where('wallet_id', $walletId)->whereNull('deleted_at')->get(['type', 'amount']);
        $sum = fn ($rows) => $rows->reduce(fn (string $sum, object $lock) => bcadd($sum, (string) $lock->amount, self::SCALE), '0');

        [$admin, $system] = $locks->partition(fn (object $lock) => $lock->type === 'admin');

        // Admin unblocks are negative rows. Net negative means an admin released something
        // with no record of its own, which must not count against the other locks.
        $adminNet = $sum($admin);

        return bcadd($sum($system), bccomp($adminNet, '0', self::SCALE) > 0 ? $adminNet : '0', self::SCALE);
    }

    /** What the wallet's finished limit orders should have released but did not. */
    private function unreleased(object $wallet, int $precision): string
    {
        $total = '0';
        $releases = 0;

        $fills = DB::table('spot_orders as o')
            ->join('markets as m', 'm.id', '=', 'o.market_id')
            ->join('spot_trades as t', fn ($join) => $join->on('t.maker_order_id', '=', 'o.id')->orOn('t.taker_order_id', '=', 'o.id'))
            ->where('o.user_id', $wallet->user_id)
            ->where('o.type', 'limit')
            ->where('o.source', 'user')
            ->where('t.created_at', '>=', self::SINCE)
            ->where(fn ($query) => $query
                ->where(fn ($buy) => $buy->where('o.side', 'buy')->where('m.quote_currency', $wallet->currency_symbol))
                ->orWhere(fn ($sell) => $sell->where('o.side', 'sell')->where('m.base_currency', $wallet->currency_symbol)))
            ->get(['o.side', 'o.price', 't.quantity']);

        foreach ($fills as $fill) {
            $cost = $fill->side === 'buy' ? bcmul((string) $fill->quantity, (string) $fill->price, 16) : (string) $fill->quantity;
            $total = bcadd($total, bcsub($cost, bcadd($cost, '0', $precision), 16), 16);
            $releases++;
        }

        $closed = DB::table('locked_balance_details as d')
            ->join('spot_orders as o', 'o.id', '=', 'd.spot_order_id')
            ->where('d.wallet_id', $wallet->id)
            ->where('d.type', 'spot')
            ->where('d.deleted_at', '>=', self::SINCE)
            ->get(['o.status', 'd.amount']);

        foreach ($closed as $lock) {
            // A cancel releases the lock's remaining amount. A completed order should have
            // none left: what is still there was never released.
            $released = $lock->status === 'completed' ? '0' : bcadd((string) $lock->amount, '0', $precision);
            $total = bcadd($total, bcsub((string) $lock->amount, $released, 16), 16);
            $releases++;
        }

        // Costs have more decimals than a stored lock: allow one unit of rounding per release.
        return bcadd($total, bcmul('0.00000001', (string) $releases, self::SCALE), self::SCALE);
    }
}
