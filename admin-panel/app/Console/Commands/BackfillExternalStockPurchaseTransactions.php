<?php

namespace App\Console\Commands;

use App\Enums\ApiRequestType;
use App\Enums\StockTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Models\ApiSystem\ApiRequest;
use App\Models\StockContract;
use App\Models\Transaction;
use App\Models\Wallet;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BackfillExternalStockPurchaseTransactions extends Command
{
    protected $signature = 'stock:backfill-external-purchase-transactions
                            {--execute : Insert the missing rows. Without this flag the command only previews}
                            {--force : Skip the confirmation prompt}
                            {--system= : Only contracts from this api_system.systems id}';

    protected $description = 'Insert one zero-amount reward per external API stock purchase and per gift stock contract that has no transaction. Does not change wallet balances. Contracts that already have a transaction are skipped.';

    public function handle(): int
    {
        $requests = $this->completedPurchases();
        $giftContracts = $this->giftContracts();
        $this->info('Completed external stock purchases: '.$requests->count());
        $this->info('Gift stock contracts: '.$giftContracts->count());

        if ($requests->isEmpty() && $giftContracts->isEmpty()) {
            $this->info('Nothing to do.');

            return self::SUCCESS;
        }

        $contractIds = $requests->pluck('model_id')->map(fn ($id) => (int) $id)->unique()->values();
        $contracts = StockContract::query()
            ->with('user:id,first_name,last_name')
            ->whereIn('id', $contractIds)
            ->get()
            ->keyBy('id');
        $trashedIds = StockContract::onlyTrashed()
            ->whereIn('id', $contractIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip();
        $existingIds = Transaction::query()
            ->whereIn('stock_contract_id', $contractIds)
            ->distinct()
            ->pluck('stock_contract_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $ready = collect();
        $missingContract = 0;
        $softDeleted = 0;
        $alreadyRecorded = 0;
        $duplicateRequest = 0;
        $seen = [];

        foreach ($requests as $request) {
            $contractId = (int) $request->model_id;
            if (isset($seen[$contractId])) {
                $duplicateRequest++;

                continue;
            }
            $seen[$contractId] = true;

            if ($trashedIds->has($contractId)) {
                $softDeleted++;

                continue;
            }

            $contract = $contracts->get($contractId);
            if ($contract === null) {
                $missingContract++;

                continue;
            }

            if ($existingIds->has($contractId)) {
                $alreadyRecorded++;

                continue;
            }

            $ready->push([
                'contract' => $contract,
                'system_name' => $request->system?->name,
                'from_api' => true,
            ]);
        }

        $giftWithTx = Transaction::query()
            ->whereIn('stock_contract_id', $giftContracts->pluck('id'))
            ->distinct()
            ->pluck('stock_contract_id')
            ->map(fn ($id) => (int) $id)
            ->flip();
        $giftAdded = 0;

        foreach ($giftContracts as $contract) {
            $contractId = (int) $contract->id;
            if (isset($seen[$contractId])) {
                continue;
            }
            $seen[$contractId] = true;

            if ($giftWithTx->has($contractId)) {
                $alreadyRecorded++;

                continue;
            }

            $ready->push([
                'contract' => $contract,
                'system_name' => null,
                'from_api' => false,
            ]);
            $giftAdded++;
        }
        $this->info('Gift contracts to backfill: '.$giftAdded);

        $userIds = $ready->map(fn (array $row) => $row['contract']->user_id)->unique()->values();
        $usersWithWallet = Wallet::query()
            ->where('currency_symbol', 'USDT')
            ->whereIn('user_id', $userIds)
            ->pluck('user_id');
        $walletsToCreate = $userIds->diff($usersWithWallet)->count();
        $totalValue = $ready->sum(fn (array $row) => (float) $row['contract']->total_value);

        $this->info('Already have a transaction: '.$alreadyRecorded);
        $this->info('Missing contract row: '.$missingContract);
        $this->info('Soft-deleted contract: '.$softDeleted);
        $this->info('Duplicate API request for the same contract: '.$duplicateRequest);
        $this->info('Contracts to backfill: '.$ready->count());
        $this->info('Total value: '.number_format($totalValue, 2, '.', ''));
        $this->info('USDT wallets that will be created at balance 0: '.$walletsToCreate);
        $this->comment('Wallet balances are not changed. Each contract gets one user reward transaction.');
        $this->newLine();

        if ($ready->isNotEmpty()) {
            $this->table(
                ['contract_id', 'user_id', 'system', 'total_value', 'created_at'],
                $ready->take(20)->map(fn (array $row) => [
                    $row['contract']->id,
                    $row['contract']->user_id,
                    $row['system_name'] ?? '',
                    $row['contract']->total_value,
                    $row['contract']->created_at,
                ])->all()
            );
            if ($ready->count() > 20) {
                $this->line('Showing 20 of '.$ready->count().'.');
            }
            $this->newLine();
        }

        if ($ready->isEmpty()) {
            $this->info('No missing transactions. Nothing to do.');

            return self::SUCCESS;
        }

        if (! $this->option('execute')) {
            $this->warn('Dry-run only. No rows were written. Re-run with --execute to insert.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("Insert ledger rows for {$ready->count()} contract(s)? Wallet balances will not change.")) {
            $this->info('Cancelled. No rows were written.');

            return self::SUCCESS;
        }

        $created = 0;

        try {
            foreach ($ready as $row) {
                $wrote = DB::transaction(function () use ($row) {
                    /** @var StockContract $contract */
                    $contract = $row['contract'];

                    $exists = Transaction::query()
                        ->where('stock_contract_id', $contract->id)
                        ->lockForUpdate()
                        ->exists();
                    if ($exists) {
                        return false;
                    }

                    $userWallet = Wallet::query()->firstOrCreate(
                        [
                            'user_id' => $contract->user_id,
                            'currency_symbol' => 'USDT',
                        ],
                        [
                            'balance' => 0,
                            'locked_balance' => 0,
                        ]
                    );

                    $this->insertReward($contract, $userWallet, $row['system_name'], (bool) $row['from_api']);

                    return true;
                });

                if ($wrote) {
                    $created++;
                }
            }
        } catch (\Throwable $e) {
            Log::error('stock:backfill-external-purchase-transactions failed', [
                'created_contracts' => $created,
                'error' => $e->getMessage(),
            ]);
            $this->error($e->getMessage());
            $this->error("Stopped after {$created} contract(s). Those rows are kept. Re-run to continue.");

            return self::FAILURE;
        }

        Log::info('stock:backfill-external-purchase-transactions inserted reward rows', [
            'contracts' => $created,
            'system_id' => $this->option('system'),
        ]);

        $this->info("Done. {$created} contract(s), {$created} reward transaction(s). Wallet balances were not changed.");

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, ApiRequest>
     */
    private function completedPurchases(): Collection
    {
        return ApiRequest::query()
            ->with('system:id,name')
            ->where('type', ApiRequestType::STOCK_PURCHASE->value)
            ->where('status', 'completed')
            ->where('model_type', StockContract::class)
            ->whereNotNull('model_id')
            ->when($this->option('system'), fn ($query, $systemId) => $query->where('system_id', (int) $systemId))
            ->orderBy('created_at')
            ->get();
    }

    /**
     * @return Collection<int, StockContract>
     */
    private function giftContracts(): Collection
    {
        if ($this->option('system')) {
            return collect();
        }

        return StockContract::query()
            ->with('user:id,first_name,last_name')
            ->whereHas('stock', fn ($query) => $query->where('type', StockTypeEnum::GIFT->value))
            ->orderBy('id')
            ->get();
    }

    private function insertReward(StockContract $contract, Wallet $userWallet, ?string $systemName, bool $fromApi): void
    {
        $description = 'پاداش سهام به شماره قرارداد '.$contract->contract_number;
        if ($fromApi) {
            $description .= ' از طریق API خارجی'.(filled($systemName) ? ' ('.$systemName.')' : '');
        }

        $this->insertTransaction([
            'user_id' => $contract->user_id,
            'wallet_id' => $userWallet->id,
            'stock_contract_id' => $contract->id,
            'amount' => '0',
            'balance' => (string) $userWallet->balance,
            'coin_price' => '1',
            'type' => TransactionTypeEnum::REWARD,
            'subtype' => TransactionSubTypeEnum::STOCK,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => $description,
        ], $contract);
    }

    private function insertTransaction(array $attributes, StockContract $contract): void
    {
        $transaction = new Transaction($attributes);
        $transaction->created_at = $contract->created_at;
        $transaction->updated_at = $contract->created_at;
        $transaction->save();
    }
}
