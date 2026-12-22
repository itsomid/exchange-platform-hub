<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Swaps maker and taker on the spot trades that recorded them the wrong way round.
 *
 * The matching engine took whichever order it was called with as the taker. When the
 * spot bot posted new orders it re-matched the users' resting orders, so an order that
 * had been in the book for hours was recorded as the taker of a bot order created a
 * second earlier (e.g. trade #482040).
 *
 * A trade is wrong when its taker is a limit order and either
 *   - that order was created before the maker order, or
 *   - the maker is a market order, which can never be a maker.
 *
 * Only the roles change. Price, quantity, wallets and transactions stay as they are:
 * the money moved at that price and with those fees. The commission columns move along
 * with their order, so each side keeps the fee it really paid.
 *
 * Left untouched and listed for manual review:
 *   - trades whose two orders also have a trade in the other direction (the old
 *     market-order double fills): the maker/taker pair is unique
 *   - trades whose price is not the one the engine would have recorded
 * Limit orders created within the same second are only counted: which one was first is
 * not known.
 *
 * Deploy the api-service fix first, otherwise new trades keep being recorded wrong.
 * A repaired trade no longer matches the rule, so running the command again is safe.
 */
class FixSpotMakerTaker extends Command
{
    protected $signature = 'spot:fix-maker-taker
        {--trade=* : Only check these spot trade ids}
        {--execute : Swap the roles (default: dry-run that changes nothing)}';

    protected $description = 'Swap maker and taker on spot trades that recorded them the wrong way round';

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $this->line($execute
            ? '<fg=red;options=bold>Mode: EXECUTE — maker and taker will be swapped.</>'
            : '<fg=yellow;options=bold>Mode: DRY-RUN — nothing is changed. Add --execute to swap.</>');

        $fix = [];
        $review = [];
        foreach ($this->wrongTrades() as $trade) {
            // The engine records the price of the maker, or of the limit order against a market order.
            $expectedPrice = $trade->maker_type === 'market' ? $trade->taker_price : $trade->maker_price;

            if ($trade->reverse_trade_id !== null) {
                $review[] = $this->row($trade) + ['reason' => "same orders as trade #{$trade->reverse_trade_id}"];
            } elseif (bccomp((string) $trade->price, (string) $expectedPrice, 8) !== 0) {
                $review[] = $this->row($trade) + ['reason' => 'unexpected price'];
            } else {
                $fix[] = $trade;
            }
        }

        $headers = ['Trade', 'Date', 'Price', 'Maker now → taker', 'Created', 'Taker now → maker', 'Created'];
        $this->table($headers, array_map($this->row(...), $fix));
        $this->info(count($fix).' trade(s) to swap');

        if ($review !== []) {
            $this->warn(count($review).' trade(s) left untouched, review manually:');
            $this->table([...$headers, 'Reason'], $review);
        }

        $sameSecond = $this->trades()->where('maker.type', 'limit')
            ->whereColumn('taker.created_at', 'maker.created_at')->pluck('t.id');
        if ($sameSecond->isNotEmpty()) {
            $this->warn('Both orders created in the same second, left untouched: #'.$sameSecond->implode(', #'));
        }

        return $execute && $fix !== [] ? $this->swap(collect($fix)) : self::SUCCESS;
    }

    /** Trades whose recorded taker is a limit order. */
    private function trades(): Builder
    {
        return DB::table('spot_trades as t')
            ->join('spot_orders as maker', 'maker.id', '=', 't.maker_order_id')
            ->join('spot_orders as taker', 'taker.id', '=', 't.taker_order_id')
            ->whereNull('t.deleted_at')
            ->where('taker.type', 'limit')
            ->when($this->option('trade'), fn (Builder $query, array $ids) => $query->whereIn('t.id', $ids))
            ->orderBy('t.id');
    }

    /** @return Collection<int, object> */
    private function wrongTrades(): Collection
    {
        return $this->trades()
            // Soft-deleted trades count too: the unique index covers them.
            ->leftJoin('spot_trades as reverse', fn ($join) => $join
                ->on('reverse.maker_order_id', '=', 't.taker_order_id')
                ->on('reverse.taker_order_id', '=', 't.maker_order_id'))
            ->where(fn (Builder $query) => $query
                ->where('maker.type', 'market')
                ->orWhereColumn('taker.created_at', '<', 'maker.created_at'))
            ->get([
                't.id', 't.created_at', 't.price', 't.maker_order_id', 't.taker_order_id', 'reverse.id as reverse_trade_id',
                'maker.type as maker_type', 'maker.price as maker_price', 'maker.created_at as maker_created_at',
                'taker.price as taker_price', 'taker.created_at as taker_created_at',
            ]);
    }

    /** @return array<string, mixed> */
    private function row(object $trade): array
    {
        return [
            'id' => $trade->id,
            'created_at' => $trade->created_at,
            'price' => $trade->price,
            'maker' => "#{$trade->maker_order_id} ({$trade->maker_type})",
            'maker_created_at' => $trade->maker_created_at,
            'taker' => "#{$trade->taker_order_id} (limit)",
            'taker_created_at' => $trade->taker_created_at,
        ];
    }

    /** @param Collection<int, object> $trades */
    private function swap(Collection $trades): int
    {
        $commissions = DB::table('trading_commissions')->whereIn('spot_trade_id', $trades->pluck('id'))->get();

        $path = sprintf('spot-maker-taker/%s.json', now()->format('Ymd_His'));
        $backup = [
            'spot_trades' => $trades->map(fn (object $trade) => [
                'id' => $trade->id, 'maker_order_id' => $trade->maker_order_id, 'taker_order_id' => $trade->taker_order_id,
            ]),
            'trading_commissions' => $commissions,
        ];
        if (! Storage::disk('local')->put($path, json_encode($backup, JSON_PRETTY_PRINT))) {
            $this->error("Could not write backup {$path} — nothing was changed.");

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($trades, $commissions) {
                foreach ($trades as $trade) {
                    $updated = DB::table('spot_trades')
                        ->where('id', $trade->id)
                        ->where('maker_order_id', $trade->maker_order_id)
                        ->where('taker_order_id', $trade->taker_order_id)
                        ->update([
                            'maker_order_id' => $trade->taker_order_id,
                            'taker_order_id' => $trade->maker_order_id,
                            'updated_at' => now(),
                        ]);

                    if ($updated !== 1) {
                        throw new \RuntimeException("Trade #{$trade->id} changed meanwhile");
                    }
                }

                foreach ($commissions as $commission) {
                    DB::table('trading_commissions')->where('id', $commission->id)->update([
                        'maker_commission_amount' => $commission->taker_commission_amount,
                        'maker_commission_percentage' => $commission->taker_commission_percentage,
                        'maker_commission_currency' => $commission->taker_commission_currency,
                        'taker_commission_amount' => $commission->maker_commission_amount,
                        'taker_commission_percentage' => $commission->maker_commission_percentage,
                        'taker_commission_currency' => $commission->maker_commission_currency,
                        'updated_at' => now(),
                    ]);
                }
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage().' — nothing was changed.');

            return self::FAILURE;
        }

        Log::warning('spot.fix_maker_taker', ['trades' => $trades->pluck('id')->all(), 'backup' => $path]);
        $this->info("Swapped {$trades->count()} trade(s). Backup: ".Storage::disk('local')->path($path));

        return self::SUCCESS;
    }
}
