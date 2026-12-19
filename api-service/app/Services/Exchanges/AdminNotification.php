<?php

namespace App\Services\Exchanges;

use App\Models\Admin;
use App\Models\Withdrawal;
use App\Notifications\OTCSellFailed;
use App\Notifications\RefExchangeOrderFailed;
use App\Notifications\WalletChainNotFound;
use App\Notifications\WithdrawalFailed;

class AdminNotification
{
    public static function sendWithdrawalFailed(Withdrawal $withdrawal, string $sentAmount, string $reason): void
    {
        Admin::query()->where('is_active', true)->role('tech_developers')->get()->unique('id')->each(function ($admin) use ($withdrawal, $sentAmount, $reason) {
            $admin->notify(new WithdrawalFailed($withdrawal, $sentAmount, $reason));
        });
    }

    public static function sendRefExchangeOrderFailed(RefExchangeOrderFailed $notification): void
    {
        Admin::query()->where('is_active', true)->role(['super_admin', 'admin'])->get()->unique('id')->each(
            fn ($admin) => $admin->notify($notification)
        );
    }

    public static function sendRefExchangeNotEnoughBalance(
        string $exchangeName,
        string $marketName,
        string $amount,
        string $orderType = 'sell',
        string $url = '/transactions',
    ): void {
        Admin::query()->where('is_active', true)->role(['super_admin','tech_developers'])->get()->unique('id')->each(function ($admin) use ($exchangeName, $marketName, $amount, $orderType, $url) {
            $admin->notify(new \App\Notifications\RefExchangeNotEnoughBalance($exchangeName, $marketName, $amount, $orderType, $url));
        });
    }

    public static function sendWalletChainNotFound(
        int $userId,
        string $currencySymbol,
        string $chainSymbol,
        string $availableChains,
        int $walletChainId,
    ): void {
        Admin::query()->where('is_active', true)->role(['super_admin', 'tech_developers'])->get()->unique('id')->each(
            function ($admin) use ($userId, $currencySymbol, $chainSymbol, $availableChains, $walletChainId) {
                $admin->notify(new WalletChainNotFound($userId, $currencySymbol, $chainSymbol, $availableChains, $walletChainId));
            }
        );
    }

    public static function sendSellFailed(
        int    $otcOrderId,
        int    $userId,
        string $marketName,
        string $sellAmount,
        string $receivedAmount,
        string $buyerQuoteWalletBalance,
        string $reason,
    ): void {
        Admin::query()->where('is_active', true)->role(['super_admin', 'admin'])->get()->unique('id')->each(
            function ($admin) use ($otcOrderId, $userId, $marketName, $sellAmount, $receivedAmount, $buyerQuoteWalletBalance, $reason) {
                $admin->notify(new OTCSellFailed(
                    $otcOrderId,
                    $userId,
                    $marketName,
                    $sellAmount,
                    $receivedAmount,
                    $buyerQuoteWalletBalance,
                    $reason,
                ));
            }
        );
    }
}
