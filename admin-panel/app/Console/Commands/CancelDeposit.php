<?php

namespace App\Console\Commands;

use App\Enums\DepositStatusEnum;
use App\Helpers\Math;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\Wallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CancelDeposit extends Command
{
    protected $signature = 'deposits:cancel
                            {deposit : Deposit id}
                            {--execute : Apply the cancel. Without this flag the command only previews}
                            {--skip-balance : Leave the wallet balance unchanged}';

    protected $description = 'Cancel a confirmed deposit: deduct the wallet, hide the deposit, and soft-delete its transactions.';

    public function handle(): int
    {
        $deposit = Deposit::query()->with('user')->find($this->argument('deposit'));
        if (! $deposit) {
            $this->error('واریز پیدا نشد.');

            return self::FAILURE;
        }

        $skipBalance = (bool) $this->option('skip-balance');
        $execute = (bool) $this->option('execute');
        $wallet = $this->walletFor($deposit);
        $transactions = Transaction::query()
            ->where('deposit_id', $deposit->id)
            ->orderBy('id')
            ->get();

        $blockers = $this->blockers($deposit, $wallet, $skipBalance);

        $this->line($execute
            ? '<fg=red;options=bold>حالت: اجرا — تغییرات ذخیره می‌شود</>'
            : '<fg=yellow;options=bold>حالت: پیش‌نمایش — چیزی ذخیره نمی‌شود. برای اعمال --execute را اضافه کنید.</>');
        $this->newLine();

        $balanceAfter = $wallet?->balance;
        if ($wallet && ! $skipBalance && $deposit->amount !== null && $this->balanceCovers($wallet, $deposit)) {
            $balanceAfter = Math::sub($wallet->balance, $deposit->amount);
        }

        $this->table(
            ['field', 'value'],
            [
                ['deposit_id', $deposit->id],
                ['user', $deposit->user_id.($deposit->user?->email ? ' / '.$deposit->user->email : '')],
                ['currency', $deposit->currency_symbol],
                ['amount', $deposit->amount],
                ['status', $deposit->status->value],
                ['transaction_hash', $deposit->transaction_hash ?: '—'],
                ['wallet_id', $wallet?->id ?? '—'],
                ['balance_now', $wallet?->balance ?? '—'],
                ['balance_after', $skipBalance ? ($wallet?->balance ?? '—').' (بدون تغییر)' : ($balanceAfter ?? '—')],
                ['deduct_balance', $skipBalance ? 'خیر' : 'بله'],
                ['transactions', $transactions->count()],
            ]
        );

        if ($transactions->isNotEmpty()) {
            $this->newLine();
            $this->info('تراکنش‌هایی که از لیست حذف می‌شوند:');
            $this->table(
                ['id', 'amount', 'type', 'status', 'created_at'],
                $transactions->map(fn (Transaction $tx) => [
                    $tx->id,
                    $tx->amount,
                    $tx->type?->value ?? $tx->type,
                    $tx->status?->value ?? $tx->status,
                    $tx->created_at,
                ])->all()
            );
        }

        if ($blockers !== []) {
            $this->newLine();
            foreach ($blockers as $blocker) {
                $this->error($blocker);
            }

            return self::FAILURE;
        }

        if (! $execute) {
            $this->newLine();
            $flags = $skipBalance ? ' --skip-balance' : '';
            $this->warn('برای اعمال: php artisan deposits:cancel '.$deposit->id.$flags.' --execute');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($deposit, $skipBalance) {
                $locked = Deposit::query()->whereKey($deposit->id)->lockForUpdate()->first();
                if ($locked->status !== DepositStatusEnum::CONFIRMED) {
                    throw new RuntimeException('فقط واریز تاییدشده قابل لغو است. وضعیت فعلی: '.$locked->status->value);
                }

                if (! $skipBalance) {
                    $lockedWallet = $this->walletFor($locked, lock: true);
                    if (! $lockedWallet || $locked->amount === null || ! $this->balanceCovers($lockedWallet, $locked)) {
                        throw new RuntimeException('موجودی کیف پول از مبلغ واریز کمتر است. هیچ تغییری اعمال نشد.');
                    }

                    $lockedWallet->balance = Math::sub($lockedWallet->balance, $locked->amount);
                    $lockedWallet->save();
                }

                Transaction::query()->where('deposit_id', $locked->id)->delete();

                $note = 'لغو شده با دستور deposits:cancel در '.now()->format('Y-m-d H:i:s');
                $locked->update([
                    'status' => DepositStatusEnum::CANCELLED,
                    'description' => $locked->description ? $locked->description.' | '.$note : $note,
                ]);
            });
        } catch (RuntimeException $exception) {
            $this->newLine();
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $deposit->refresh();
        $wallet?->refresh();

        $this->newLine();
        $this->info('واریز #'.$deposit->id.' لغو شد.');
        $this->line('وضعیت: '.$deposit->status->value);
        $this->line('موجودی کیف پول: '.($wallet?->balance ?? 'بدون تغییر'));
        $this->line('هش تراکنش نگه داشته شد تا این واریز دوباره اعمال نشود.');

        return self::SUCCESS;
    }

    private function walletFor(Deposit $deposit, bool $lock = false): ?Wallet
    {
        $query = Wallet::query()
            ->where('user_id', $deposit->user_id)
            ->where('currency_symbol', $deposit->currency_symbol);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * @return list<string>
     */
    private function blockers(Deposit $deposit, ?Wallet $wallet, bool $skipBalance): array
    {
        $blockers = [];

        if ($deposit->status !== DepositStatusEnum::CONFIRMED) {
            $blockers[] = 'فقط واریز تاییدشده قابل لغو است. وضعیت فعلی: '.$deposit->status->value;
        }

        if (! $skipBalance) {
            if ($deposit->amount === null) {
                $blockers[] = 'مبلغ واریز خالی است.';
            }
            if (! $wallet) {
                $blockers[] = 'کیف پول این کوین برای کاربر پیدا نشد.';
            } elseif ($deposit->amount !== null && ! $this->balanceCovers($wallet, $deposit)) {
                $blockers[] = 'موجودی کیف پول از مبلغ واریز کمتر است.';
            }
        }

        return $blockers;
    }

    private function balanceCovers(Wallet $wallet, Deposit $deposit): bool
    {
        return Math::comp($wallet->balance, $deposit->amount) >= 0;
    }
}
