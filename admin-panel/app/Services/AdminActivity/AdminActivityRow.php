<?php

namespace App\Services\AdminActivity;

use App\Enums\AdminActivityAction;
use App\Enums\FinancialBlockReasonsEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\WithdrawalStatusEnum;
use App\Helpers\DateFormatter;
use App\Models\Admin;
use App\Models\User;

final class AdminActivityRow
{
    public function __construct(
        public string $occurredAt,
        public string $adminName,
        public string $actionKey,
        public string $actionLabel,
        public ?string $userLabel,
        public ?string $userUrl,
        public ?string $currency,
        public ?string $amount,
        public bool $amountIsPositive,
        public ?string $description,
        public string $statusLabel,
        public ?string $linkUrl,
        public string $linkLabel,
    ) {}

    public static function from(object $row, ?Admin $admin, ?User $user): self
    {
        $action = AdminActivityAction::tryFrom((string) $row->action_key);
        [$linkUrl, $linkLabel] = self::link($row);
        $amount = $row->amount === null ? null : (string) $row->amount;

        return new self(
            occurredAt: $row->occurred_at
                ? DateFormatter::convertToPersianDate($row->occurred_at, '%Y/%m/%d H:i')
                : '—',
            adminName: $admin?->fullname() ?? ('#'.$row->admin_id),
            actionKey: (string) $row->action_key,
            actionLabel: $action?->label() ?? (string) $row->action_key,
            userLabel: $user ? trim($user->fullname().' | '.$user->email) : null,
            userUrl: $user ? route('admin.inquiry.user-details', $user) : null,
            currency: $row->currency_symbol ?: null,
            amount: $amount,
            amountIsPositive: $amount !== null && (float) $amount >= 0,
            description: self::description($row),
            statusLabel: self::statusLabel((string) $row->status_key),
            linkUrl: $linkUrl,
            linkLabel: $linkLabel,
        );
    }

    private static function description(object $row): ?string
    {
        $reason = $row->meta
            ? FinancialBlockReasonsEnum::tryFrom((string) $row->meta)?->label()
            : null;
        $text = trim((string) ($row->description ?? ''));
        $parts = array_values(array_filter([$reason, $text !== '' ? $text : null]));

        return $parts === [] ? null : implode(' — ', $parts);
    }

    private static function statusLabel(string $key): string
    {
        return match ($key) {
            'removed' => 'برداشته‌شده',
            'expired' => 'منقضی',
            'active' => 'فعال',
            'locked' => 'مسدود',
            'unlocked' => 'آزاد',
            default => WithdrawalStatusEnum::tryFrom($key)?->label()
                ?? TransactionStatusEnum::tryFrom($key)?->label()
                ?? $key,
        };
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private static function link(object $row): array
    {
        if (! $row->user_id) {
            return [null, ''];
        }

        return match ($row->source) {
            'financial_block' => [route('admin.user.financial-block.getBlocks', $row->user_id), 'محدودیت‌ها'],
            'locked_balance' => [route('admin.wallet.index', $row->user_id), 'کیف پول'],
            default => [route('admin.inquiry.user-details', $row->user_id), 'کاربر'],
        };
    }
}
