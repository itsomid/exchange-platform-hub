<?php

namespace App\Enums;

enum AdminActivityAction: string
{
    case MANUAL_DEPOSIT = 'manual_deposit';
    case MANUAL_WITHDRAWAL = 'manual_withdrawal';
    case WITHDRAWAL_APPROVED = 'withdrawal_approved';
    case WITHDRAWAL_REJECTED = 'withdrawal_rejected';
    case WITHDRAWAL_CANCEL_QUEUED = 'withdrawal_cancel_queued';
    case BLOCK_DEPOSIT = 'block_deposit';
    case BLOCK_WITHDRAW = 'block_withdraw';
    case BLOCK_TRADE = 'block_trade';
    case BALANCE_LOCK = 'balance_lock';
    case BALANCE_UNLOCK = 'balance_unlock';

    public function label(): string
    {
        return match ($this) {
            self::MANUAL_DEPOSIT => 'واریز دستی',
            self::MANUAL_WITHDRAWAL => 'برداشت دستی',
            self::WITHDRAWAL_APPROVED => 'تأیید برداشت',
            self::WITHDRAWAL_REJECTED => 'رد برداشت در انتظار تأیید',
            self::WITHDRAWAL_CANCEL_QUEUED => 'لغو برداشت در صف',
            self::BLOCK_DEPOSIT => 'بلاک واریز',
            self::BLOCK_WITHDRAW => 'بلاک برداشت',
            self::BLOCK_TRADE => 'بلاک معامله',
            self::BALANCE_LOCK => 'مسدودسازی موجودی',
            self::BALANCE_UNLOCK => 'آزادسازی موجودی',
        };
    }
}
