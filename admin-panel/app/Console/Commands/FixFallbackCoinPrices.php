<?php

namespace App\Console\Commands;

use App\Enums\TransactionSubTypeEnum;
use App\Helpers\Math;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Repairs transactions stored with a wrong coin_price.
 *
 * 1. Transactions stored with coin_price = 1 because their coin had no market yet
 * (Currency::exchangePrice falls back to 1), and the usdt_value of the deposit or
 * withdrawal they belong to, which was calculated with the same price.
 *
 * The real price is the close of the 1-minute candle the transaction was made in:
 * Binance, except MLN (Coinbase), LIT (OKX) and PUNDIAI (Gate.io, 1-hour candle),
 * which had no Binance candle at that time.
 *
 * NEO #39786 / #39788 are not here: spot trade #46346 really was filled at 1 USDT.
 *
 * 2. OTC referral commissions are paid in USDT but were stored with the price of the
 * traded coin (otc_orders.price): their coin_price becomes 1.
 */
class FixFallbackCoinPrices extends Command
{
    protected $signature = 'transactions:fix-fallback-coin-prices
        {--execute : Write the changes (default: preview only, nothing is written)}';

    protected $description = 'Set the real coin_price on transactions recorded with the fallback price of 1, and 1 on USDT referral commissions';

    /** transaction id => [coin, real price] */
    public const PRICES = [
        38797 => ['POL', '0.07744'],
        38815 => ['S', '0.0329'],
        38818 => ['ARB', '0.0878'],
        38861 => ['AXS', '0.995'],
        38898 => ['AXS', '0.998'],
        40390 => ['S', '0.03177'],
        40453 => ['POL', '0.07831'],
        40454 => ['AXS', '0.961'],
        42809 => ['ARB', '0.0843'],
        42829 => ['ARB', '0.084'],
        57034 => ['MLN', '1.37'],
        57236 => ['CVC', '0.02028'],
        58424 => ['AAVE', '94.46'], // the market existed, but its price was still 0
        58430 => ['GTC', '0.068'],
        58431 => ['GTC', '0.069'],
        58432 => ['GTC', '0.069'],
        59386 => ['NMR', '10.06'],
        59387 => ['NMR', '10.06'],
        59388 => ['NMR', '10.06'],
        62292 => ['PUNDIAI', '0.4744'],
        62293 => ['PUNDIAI', '0.4744'],
        62294 => ['PUNDIAI', '0.4744'],
        62300 => ['YFI', '2123'],
        62301 => ['YFI', '2123'],
        62302 => ['YFI', '2123'],
        62303 => ['CAKE', '1.416'],
        62304 => ['CAKE', '1.416'],
        62305 => ['CAKE', '1.416'],
        64734 => ['COMP', '16.54'],
        64735 => ['COMP', '16.55'],
        64736 => ['COMP', '16.55'],
        64755 => ['CVX', '1.363'],
        64756 => ['CVX', '1.366'],
        64757 => ['CVX', '1.366'],
        105555 => ['SKY', '0.06718'],
        105556 => ['SKY', '0.06718'],
        105557 => ['SKY', '0.06718'],
        105558 => ['WLD', '0.4726'],
        105559 => ['WLD', '0.4732'],
        105560 => ['WLD', '0.4732'],
        105577 => ['ENA', '0.1596'],
        105578 => ['ENA', '0.1597'],
        105579 => ['ENA', '0.1597'],
        105592 => ['LIT', '4.8319'],
        105593 => ['LIT', '4.8221'],
        105594 => ['LIT', '4.8221'],
        // Needs the 18-decimal coin_price column; Binance lists it as 1MBABYDOGE, 1,000,000 coins.
        139318 => ['BABYDOGE', '0.0000000004174'],
        139439 => ['BABYDOGE', '0.0000000004147'],
    ];

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');

        try {
            $changes = DB::transaction(fn () => $this->repair($execute) + $this->repairReferrals($execute));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage().' — nothing was changed.');

            return self::FAILURE;
        }

        if ($changes === 0) {
            $this->info('All prices are already repaired. Nothing to do.');
        } elseif ($execute) {
            Log::warning('transactions.fix_fallback_coin_prices', ['prices' => self::PRICES]);
            $this->info("Committed {$changes} transaction(s).");
        } else {
            $this->warn("Preview of {$changes} transaction(s), nothing was written. To apply: php artisan transactions:fix-fallback-coin-prices --execute");
        }

        return self::SUCCESS;
    }

    private function repair(bool $execute): int
    {
        $transactions = DB::table('transactions')->join('wallets', 'wallets.id', '=', 'transactions.wallet_id')
            ->whereIn('transactions.id', array_keys(self::PRICES))->lockForUpdate()
            ->get(['transactions.*', 'wallets.currency_symbol'])->keyBy('id');

        $rows = [];
        foreach (self::PRICES as $id => [$coin, $price]) {
            $tx = $transactions[$id] ?? throw new \RuntimeException("Transaction #{$id} not found");

            if ($tx->currency_symbol !== $coin) {
                throw new \RuntimeException("Transaction #{$id} is in {$tx->currency_symbol}, not {$coin}");
            }
            if (Math::comp($tx->coin_price, $price) === 0) {
                continue;
            }
            $recorded = $tx->coin_price;
            if (Math::comp($recorded, '1') !== 0 && Math::comp($recorded, '0') !== 0) {
                // Someone already set a real price: keep it.
                $this->warn("Skipped transaction #{$id} ({$coin}): it already has a price, ".rtrim(rtrim($recorded, '0'), '.')." (this command would set {$price}).");
                continue;
            }
            if ($tx->journal_entry_number !== null) {
                throw new \RuntimeException("Transaction #{$id} is already in accounting and needs a reversal entry, not an edit");
            }

            [$table, $linkedId] = $tx->deposit_id ? ['deposits', $tx->deposit_id] : ['withdrawals', $tx->withdrawal_id];
            $value = null;
            if ($linkedId) {
                $linked = DB::table($table)->where('id', $linkedId)->lockForUpdate()->first();
                if (! $linked || $linked->currency_symbol !== $coin || Math::comp($linked->usdt_value, bcmul($linked->amount, $recorded, 8)) !== 0) {
                    throw new \RuntimeException("{$table} #{$linkedId} is not in the expected state");
                }
                $value = bcmul($linked->amount, $price, 8);
            }

            $rows[] = [$id, $tx->created_at, $coin, $tx->amount, $recorded, $price, $linkedId ? "{$table} #{$linkedId}" : '-', $linked->usdt_value ?? '-', $value ?? '-'];

            if ($execute) {
                DB::table('transactions')->where('id', $id)->update(['coin_price' => $price, 'updated_at' => now()]);
                if ($linkedId) {
                    DB::table($table)->where('id', $linkedId)->update(['usdt_value' => $value, 'updated_at' => now()]);
                }
            }
            unset($linked);
        }

        if ($rows) {
            $this->table(['Tx', 'Date', 'Coin', 'Amount', 'Price now', 'Price after', 'Linked to', 'usdt_value now', 'usdt_value after'], $rows);
        }

        return count($rows);
    }

    private function repairReferrals(bool $execute): int
    {
        $rows = DB::table('transactions')
            ->join('wallets', 'wallets.id', '=', 'transactions.wallet_id')
            ->join('otc_orders', 'otc_orders.id', '=', 'transactions.otc_order_id')
            ->whereIn('transactions.subtype', [TransactionSubTypeEnum::REFERRAL_INTRODUCER->value, TransactionSubTypeEnum::REFERRAL_FRIEND->value])
            ->where('wallets.currency_symbol', 'USDT')
            ->where('transactions.coin_price', '<>', 1)
            ->whereColumn('transactions.coin_price', 'otc_orders.price')
            ->lockForUpdate()
            ->get(['transactions.id', 'transactions.amount', 'transactions.coin_price', 'transactions.journal_entry_number']);

        if ($rows->isEmpty()) {
            return 0;
        }
        if ($rows->whereNotNull('journal_entry_number')->isNotEmpty()) {
            throw new \RuntimeException('Some referral transactions are already in accounting and need reversal entries, not edits');
        }

        $abs = fn ($row) => ltrim($row->amount, '-');
        $this->table(['USDT referral transactions', 'First', 'Last', 'Value now', 'Value after'], [[
            $rows->count(),
            '#'.$rows->min('id'),
            '#'.$rows->max('id'),
            bcadd($rows->reduce(fn ($sum, $row) => Math::add($sum, Math::mul($abs($row), $row->coin_price)), '0'), '0', 8),
            bcadd($rows->reduce(fn ($sum, $row) => Math::add($sum, $abs($row)), '0'), '0', 8),
        ]]);

        if ($execute) {
            DB::table('transactions')->whereIn('id', $rows->pluck('id'))->update(['coin_price' => 1, 'updated_at' => now()]);
        }

        return $rows->count();
    }
}
