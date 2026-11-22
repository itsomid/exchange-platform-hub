<?php

namespace App\Services\AdminActivity;

use App\Enums\LockedBalanceTypeEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Helpers\DateFormatter;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AdminActivityQuery
{
    public function paginate(array $filters, int $perPage = 50): LengthAwarePaginator
    {
        $page = max(1, (int) request()->input('page', 1));
        $branches = $this->branches($filters);
        $total = 0;
        $union = null;
        $fetch = $page * $perPage;

        foreach ($branches as $branch) {
            $total += (clone $branch['query'])->count();
            $limited = DB::query()->fromSub(
                (clone $branch['query'])
                    ->orderByDesc($branch['occurred'])
                    ->orderByDesc($branch['id'])
                    ->limit($fetch),
                'branch'
            );
            $union = $union ? $union->unionAll($limited) : $limited;
        }

        $rows = $union
            ? DB::query()->fromSub($union, 'admin_actions')
                ->orderByDesc('occurred_at')
                ->orderByDesc('source_id')
                ->forPage($page, $perPage)
                ->get()
            : collect();

        return new LengthAwarePaginator(
            $this->hydrate($rows),
            $total,
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );
    }

    public function count(array $filters): int
    {
        return array_sum(array_map(
            fn (array $branch) => (clone $branch['query'])->count(),
            $this->branches($filters)
        ));
    }

    public function collect(array $filters): Collection
    {
        $union = null;
        foreach ($this->branches($filters) as $branch) {
            $ordered = DB::query()->fromSub(
                (clone $branch['query'])
                    ->orderByDesc($branch['occurred'])
                    ->orderByDesc($branch['id']),
                'branch'
            );
            $union = $union ? $union->unionAll($ordered) : $ordered;
        }

        if (! $union) {
            return collect();
        }

        return $this->hydrate(
            DB::query()->fromSub($union, 'admin_actions')
                ->orderByDesc('occurred_at')
                ->orderByDesc('source_id')
                ->get()
        );
    }

    /**
     * @return array<int, array{query: Builder, occurred: string, id: string}>
     */
    private function branches(array $filters): array
    {
        $branches = [];

        if ($query = $this->manualTransactions($filters)) {
            $branches[] = ['query' => $query, 'occurred' => 'transactions.created_at', 'id' => 'transactions.id'];
        }
        if ($query = $this->withdrawalDecisions($filters)) {
            $branches[] = ['query' => $query, 'occurred' => 'withdrawals.created_at', 'id' => 'withdrawals.id'];
        }
        if ($query = $this->financialBlocks($filters)) {
            $branches[] = ['query' => $query, 'occurred' => 'user_financial_blocks.created_at', 'id' => 'user_financial_blocks.id'];
        }
        if ($query = $this->balanceLocks($filters)) {
            $branches[] = ['query' => $query, 'occurred' => 'locked_balance_details.created_at', 'id' => 'locked_balance_details.id'];
        }

        return $branches;
    }

    private function applyCreatedAt(Builder $query, string $column, array $filters): void
    {
        foreach (['from_date' => '>=', 'to_date' => '<='] as $key => $operator) {
            $value = $filters[$key] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            try {
                $day = Carbon::parse(DateFormatter::convertPersianToCarbonDate((string) $value));
            } catch (\Throwable) {
                continue;
            }

            $query->where(
                $column,
                $operator,
                $operator === '>=' ? $day->copy()->startOfDay() : $day->copy()->endOfDay()
            );
        }
    }

    private function applyAmount(Builder $query, string $column, array $filters): void
    {
        if (isset($filters['amount_min']) && $filters['amount_min'] !== '') {
            $min = (float) $filters['amount_min'];
            $query->where(function (Builder $inner) use ($column, $min) {
                $inner->where($column, '>=', $min)->orWhere($column, '<=', -$min);
            });
        }

        if (isset($filters['amount_max']) && $filters['amount_max'] !== '') {
            $max = (float) $filters['amount_max'];
            $query->where(function (Builder $inner) use ($column, $max) {
                $inner->where($column, '<=', $max)->where($column, '>=', -$max);
            });
        }
    }

    private function hasAmountFilter(array $filters): bool
    {
        return (isset($filters['amount_min']) && $filters['amount_min'] !== '')
            || (isset($filters['amount_max']) && $filters['amount_max'] !== '');
    }

    private function manualTransactions(array $filters): ?Builder
    {
        if ($this->skipsAction($filters, ['manual_deposit', 'manual_withdrawal'])) {
            return null;
        }

        $exchangeUserId = (int) config('bitexroom.user_id', 1);

        $query = DB::table('transactions')
            ->leftJoin('wallets', 'wallets.id', '=', 'transactions.wallet_id')
            ->where('transactions.subtype', TransactionSubTypeEnum::MANUAL_ADMIN->value)
            ->whereNotNull('transactions.admin_id')
            ->whereNull('transactions.deleted_at')
            ->where(function (Builder $visible) use ($exchangeUserId) {
                // Exchange leg of a user transfer is stored with this description. Skip it
                // without scanning the transactions table once per row.
                $visible->where('transactions.user_id', '!=', $exchangeUserId)
                    ->orWhereNull('transactions.description')
                    ->orWhere('transactions.description', 'not like', 'Manual transfer by admin%');
            });

        $this->applyActor($query, 'transactions.admin_id', 'transactions.user_id', $filters);
        $this->applyCurrency($query, 'wallets.currency_symbol', $filters);
        $this->applyManualAction($query, $filters['action'] ?? null);
        $this->applyAmount($query, 'transactions.amount', $filters);
        $this->applyCreatedAt($query, 'transactions.created_at', $filters);

        return $query->select([
                'transactions.created_at as occurred_at',
                'transactions.admin_id',
                'transactions.user_id',
                DB::raw("CASE WHEN transactions.type = 'withdrawal' THEN 'manual_withdrawal' WHEN transactions.type = 'deposit' THEN 'manual_deposit' WHEN transactions.amount < 0 THEN 'manual_withdrawal' ELSE 'manual_deposit' END as action_key"),
                'wallets.currency_symbol',
                'transactions.amount',
                DB::raw("CASE WHEN transactions.admin_description IS NOT NULL AND TRIM(transactions.admin_description) != '' THEN transactions.admin_description ELSE transactions.description END as description"),
                'transactions.status as status_key',
                DB::raw("'transaction' as source"),
                'transactions.id as source_id',
                DB::raw('NULL as meta'),
            ]);
    }

    private function withdrawalDecisions(array $filters): ?Builder
    {
        if ($this->skipsAction($filters, ['withdrawal_approved', 'withdrawal_rejected', 'withdrawal_cancel_queued'])) {
            return null;
        }

        $query = DB::table('withdrawals')->whereNotNull('admin_id');
        $this->applyActor($query, 'admin_id', 'user_id', $filters);
        $this->applyCurrency($query, 'currency_symbol', $filters);
        $this->applyWithdrawalAction($query, $filters['action'] ?? null);
        $this->applyAmount($query, 'withdrawals.amount', $filters);
        $this->applyCreatedAt($query, 'withdrawals.created_at', $filters);

        return $query->select([
                'created_at as occurred_at',
                'admin_id',
                'user_id',
                DB::raw("CASE WHEN status = 'rejected' AND description LIKE 'Cancelled by admin%' THEN 'withdrawal_cancel_queued' WHEN status = 'rejected' THEN 'withdrawal_rejected' ELSE 'withdrawal_approved' END as action_key"),
                'currency_symbol',
                'amount',
                'description',
                'status as status_key',
                DB::raw("'withdrawal' as source"),
                'id as source_id',
                DB::raw('NULL as meta'),
            ]);
    }

    private function financialBlocks(array $filters): ?Builder
    {
        if ($this->skipsAction($filters, ['block_deposit', 'block_withdraw', 'block_trade'])) {
            return null;
        }
        if (! empty($filters['currency']) || $this->hasAmountFilter($filters)) {
            return null;
        }

        $now = now()->toDateTimeString();
        $query = DB::table('user_financial_blocks')->whereNotNull('admin_id');
        $this->applyActor($query, 'admin_id', 'user_id', $filters);
        $this->applyBlockAction($query, $filters['action'] ?? null);
        $this->applyCreatedAt($query, 'user_financial_blocks.created_at', $filters);

        return $query->select([
                'created_at as occurred_at',
                'admin_id',
                'user_id',
                DB::raw("CASE action WHEN 'deposit' THEN 'block_deposit' WHEN 'trade' THEN 'block_trade' ELSE 'block_withdraw' END as action_key"),
                DB::raw('NULL as currency_symbol'),
                DB::raw('NULL as amount'),
                'description',
                DB::raw("CASE WHEN deleted_at IS NOT NULL THEN 'removed' WHEN restricted_until IS NOT NULL AND restricted_until < '{$now}' THEN 'expired' ELSE 'active' END as status_key"),
                DB::raw("'financial_block' as source"),
                'id as source_id',
                'reason as meta',
            ]);
    }

    private function balanceLocks(array $filters): ?Builder
    {
        if ($this->skipsAction($filters, ['balance_lock', 'balance_unlock'])) {
            return null;
        }

        $query = DB::table('locked_balance_details')
            ->join('wallets', 'wallets.id', '=', 'locked_balance_details.wallet_id')
            ->where('locked_balance_details.type', LockedBalanceTypeEnum::ADMIN->value)
            ->whereNotNull('locked_balance_details.admin_id');

        $this->applyActor($query, 'locked_balance_details.admin_id', 'wallets.user_id', $filters);
        $this->applyCurrency($query, 'wallets.currency_symbol', $filters);
        if (($filters['action'] ?? null) === 'balance_lock') {
            $query->where('locked_balance_details.amount', '>=', 0);
        }
        if (($filters['action'] ?? null) === 'balance_unlock') {
            $query->where('locked_balance_details.amount', '<', 0);
        }
        $this->applyAmount($query, 'locked_balance_details.amount', $filters);
        $this->applyCreatedAt($query, 'locked_balance_details.created_at', $filters);

        return $query->select([
                'locked_balance_details.created_at as occurred_at',
                'locked_balance_details.admin_id',
                'wallets.user_id',
                DB::raw("CASE WHEN locked_balance_details.amount < 0 THEN 'balance_unlock' ELSE 'balance_lock' END as action_key"),
                'wallets.currency_symbol',
                'locked_balance_details.amount',
                'locked_balance_details.description',
                DB::raw("CASE WHEN locked_balance_details.amount < 0 THEN 'unlocked' ELSE 'locked' END as status_key"),
                DB::raw("'locked_balance' as source"),
                'locked_balance_details.id as source_id',
                DB::raw('NULL as meta'),
            ]);
    }

    private function skipsAction(array $filters, array $actions): bool
    {
        return ! empty($filters['action']) && ! in_array($filters['action'], $actions, true);
    }

    private function applyActor(Builder $query, string $adminColumn, string $userColumn, array $filters): void
    {
        if (! empty($filters['admin_id'])) {
            $query->where($adminColumn, (int) $filters['admin_id']);
        }
        if (! empty($filters['user'])) {
            $query->where($userColumn, (int) $filters['user']);
        }
    }

    private function applyCurrency(Builder $query, string $column, array $filters): void
    {
        if (! empty($filters['currency'])) {
            $query->where($column, $filters['currency']);
        }
    }

    private function applyManualAction(Builder $query, ?string $action): void
    {
        if ($action === 'manual_deposit') {
            $query->where(function (Builder $match) {
                $match->where('transactions.type', 'deposit')
                    ->orWhere(function (Builder $other) {
                        $other->whereNotIn('transactions.type', ['deposit', 'withdrawal'])
                            ->where('transactions.amount', '>=', 0);
                    });
            });
        }

        if ($action === 'manual_withdrawal') {
            $query->where(function (Builder $match) {
                $match->where('transactions.type', 'withdrawal')
                    ->orWhere(function (Builder $other) {
                        $other->whereNotIn('transactions.type', ['deposit', 'withdrawal'])
                            ->where('transactions.amount', '<', 0);
                    });
            });
        }
    }

    private function applyWithdrawalAction(Builder $query, ?string $action): void
    {
        if ($action === 'withdrawal_cancel_queued') {
            $query->where('status', 'rejected')->where('description', 'like', 'Cancelled by admin%');
        }

        if ($action === 'withdrawal_rejected') {
            $query->where('status', 'rejected')
                ->where(function (Builder $match) {
                    $match->whereNull('description')->orWhere('description', 'not like', 'Cancelled by admin%');
                });
        }

        if ($action === 'withdrawal_approved') {
            $query->where('status', '!=', 'rejected');
        }
    }

    private function applyBlockAction(Builder $query, ?string $action): void
    {
        if ($action === 'block_deposit') {
            $query->where('action', 'deposit');
        }
        if ($action === 'block_trade') {
            $query->where('action', 'trade');
        }
        if ($action === 'block_withdraw') {
            $query->whereNotIn('action', ['deposit', 'trade']);
        }
    }

    private function hydrate(Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $admins = Admin::query()
            ->whereIn('id', $rows->pluck('admin_id')->filter()->unique())
            ->get()
            ->keyBy('id');
        $users = User::query()
            ->whereIn('id', $rows->pluck('user_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        return $rows->map(fn (object $row) => AdminActivityRow::from(
            $row,
            $admins->get($row->admin_id),
            $users->get($row->user_id),
        ));
    }
}
