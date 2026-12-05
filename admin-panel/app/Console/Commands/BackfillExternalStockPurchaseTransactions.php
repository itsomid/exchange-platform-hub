<?php

namespace App\Console\Commands;

use App\Enums\ApiRequestType;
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

    protected $description = 'Insert the missing stock ledger rows for completed external API purchases. Does not change wallet balances.';

    public function handle(): int
    {
        $exchangeUserId = (int) config('bitexroom.user_id');
        if ($exchangeUserId < 1) {
            $this->error('BITEXROOM_USER_ID / config(bitexroom.user_id) is missing or invalid. Aborting.');

            return self::FAILURE;
        }

        $exchangeWallet = Wallet::query()
            ->where('user_id', $exchangeUserId)
            ->where('currency_symbol', 'USDT')
            ->first();

        if ($exchangeWallet === null) {
            $this->error("Exchange USDT wallet for user_id {$exchangeUserId} was not found. Aborting.");

            return self::FAILURE;
        }

        $requests = $this->completedPurchases();
        $this->info('Completed external stock purchases: '.$requests->count());

        if ($requests->isEmpty()) {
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
            ]);
        }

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
        $this->comment('Wallet balances are not changed. Each contract gets a user buy and an exchange sell.');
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
                $wrote = DB::transaction(function () use ($row, $exchangeWallet, $exchangeUserId) {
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

                    $this->insertPair($contract, $userWallet, $exchangeWallet, $exchangeUserId, $row['system_name']);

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

        Log::info('stock:backfill-external-purchase-transactions inserted ledger rows', [
            'contracts' => $created,
            'exchange_user_id' => $exchangeUserId,
            'system_id' => $this->option('system'),
        ]);

        $this->info("Done. {$created} contract(s), ".($created * 2).' transaction row(s). Wallet balances were not changed.');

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

    private function insertPair(
        StockContract $contract,
        Wallet $userWallet,
        Wallet $exchangeWallet,
        int $exchangeUserId,
        ?string $systemName
    ): void {
        $amount = bcadd((string) $contract->total_value, '0', 8);
        $via = 'از طریق API خارجی'
            .(filled($systemName) ? ' ('.$systemName.')' : '');
        $buyer = trim((string) $contract->user?->fullname()) ?: ('user #'.$contract->user_id);

        $this->insertTransaction([
            'user_id' => $contract->user_id,
            'wallet_id' => $userWallet->id,
            'stock_contract_id' => $contract->id,
            'amount' => bcsub('0', $amount, 8),
            'balance' => (string) $userWallet->balance,
            'coin_price' => '1',
            'type' => TransactionTypeEnum::BUY,
            'subtype' => TransactionSubTypeEnum::STOCK,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => 'خرید سهام به شماره قرارداد '.$contract->contract_number.' '.$via,
        ], $contract);

        $this->insertTransaction([
            'user_id' => $exchangeUserId,
            'wallet_id' => $exchangeWallet->id,
            'stock_contract_id' => $contract->id,
            'amount' => $amount,
            'balance' => (string) $exchangeWallet->balance,
            'coin_price' => '1',
            'type' => TransactionTypeEnum::SELL,
            'subtype' => TransactionSubTypeEnum::STOCK,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => sprintf('بابت خرید سهام شماره %s توسط %s %s', $contract->contract_number, $buyer, $via),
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
