<?php

use App\Http\Controllers\V1\Currency\ConfigController;
use App\Http\Controllers\V1\Wallet\WalletController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\V1\Stock\StockContractController;
use App\Http\Controllers\V1\Stock\StockTradeController;
use App\Http\Controllers\V1\Stock\StockController;
use App\Http\Controllers\V1\Market\MarketController;
use App\Http\Controllers\V1\Market\MarketOverviewController;
use App\Http\Controllers\V1\Market\MarketSparklineController;
use App\Http\Controllers\V1\Market\CoinPriceVoteController;
use App\Http\Controllers\V1\Market\HeroMarketController;
use App\Http\Middleware\FinancialWithdrawalBlockMiddleware;
use App\Http\Middleware\FinancialTradeBlockMiddleware;




Route::get('/captcha', [\App\Http\Controllers\CaptchaController::class, '__invoke'])->withoutMiddleware(['auth:sanctum', 'verified']);

Route::get('/education-menu', [\App\Http\Controllers\V1\Site\EducationMenuController::class, 'show'])
    ->withoutMiddleware(['auth:sanctum', 'verified']);

Route::prefix('/profile')->group(function () {
    Route::get('/show', [\App\Http\Controllers\V1\Profile\UserController::class, 'show'])->name('user.show');
    Route::patch('/change-password', [\App\Http\Controllers\V1\Profile\UserController::class, 'changePassword'])->name('user.change-password');
    Route::patch('/update-profile', [\App\Http\Controllers\V1\Profile\UserController::class, 'updateProfile'])->name('user.update-profile');
    Route::get('/sessions/active', [\App\Http\Controllers\V1\Profile\SessionController::class, 'active'])->name('user.active-sessions');
    Route::delete('/sessions/others', [\App\Http\Controllers\V1\Profile\SessionController::class, 'destroyOthers'])->name('user.sessions.destroy-others');
    Route::delete('/sessions/{tokenId}', [\App\Http\Controllers\V1\Profile\SessionController::class, 'destroy'])->name('user.sessions.destroy')->whereNumber('tokenId');
});

// ReferralCode
Route::prefix('/referral-codes')->group(function () {
    Route::post('/', [App\Http\Controllers\V1\User\ReferralCodeController::class, 'store'])->name('referral-codes.store');
    Route::get('/', [App\Http\Controllers\V1\User\ReferralCodeController::class, 'lists'])->name('referral-codes.lists');

    Route::get('/referred-users/{referralCode}', [\App\Http\Controllers\V1\User\ReferralCodeUsageController::class, 'registeredUsers'])->name('referral-codes-usage.registered-users');
    Route::get('/referred-users/{userId}/owner-profits', [\App\Http\Controllers\V1\User\ReferralCodeUsageController::class, 'ownerProfits'])->name('referral-codes-usage.profits');
});

// Currency
Route::prefix('/currencies')->group(function () {
    Route::get('/deposit-withdraw-config', [ConfigController::class, 'depositWithdrawConfig'])->name('currencies.deposit-withdraw-config');
    Route::get('/all-deposit-withdraw-config', [ConfigController::class, 'allDepositWithdrawConfig'])->name('currencies.all-deposit-withdraw-config');
    Route::get('/list', [\App\Http\Controllers\V1\Currency\CurrencyListController::class, '__invoke'])->name('currencies.list')->withoutMiddleware(['auth:sanctum', 'verified']);
});

// Wallet
Route::prefix('/wallets')->group(function () {
    Route::post('/generate-address', [WalletController::class, 'generateAddress'])->name('wallets.generate-address');
    Route::post('/refresh', [WalletController::class, 'refresh'])->name('wallets.refresh')->middleware(['throttle:wallet-check']);
    Route::post('/watch-deposit', [WalletController::class, 'watchDeposit'])->name('wallets.watch-deposit');
    Route::delete('/watch-deposit', [WalletController::class, 'unwatchDeposit'])->name('wallets.unwatch-deposit');
    Route::get('/lists', [WalletController::class, 'lists'])->name('wallets.lists');
    Route::get('/value-usdt', [WalletController::class, 'assetsUSDTValue'])->name('wallets.value-usdt');

    Route::get('/deposits', [\App\Http\Controllers\V1\Wallet\DepositController::class, 'lists'])->name('wallets.deposits');
    Route::get('/withdrawals', [\App\Http\Controllers\V1\Wallet\WithdrawController::class, 'lists'])->name('wallets.withdrawals');
    Route::post('/withdrawal', [\App\Http\Controllers\V1\Wallet\WithdrawController::class, '__invoke'])->name('wallets.withdraw')->middleware([FinancialWithdrawalBlockMiddleware::class]);

    Route::get('/check-withdrawal-limit', [\App\Http\Controllers\V1\Wallet\WithdrawController::class, 'checkWithdrawalLimit']);

    Route::get('/{currencySymbol}', [WalletController::class, 'show'])->name('wallets.show');
});
Route::prefix('saved-addresses')->group(function () {
    Route::get('/addresses', [\App\Http\Controllers\V1\Wallet\SavedAddressController::class, 'lists']);
    Route::post('/addresses', [\App\Http\Controllers\V1\Wallet\SavedAddressController::class, 'save']);
    Route::delete('/addresses/{savedAddressId}', [\App\Http\Controllers\V1\Wallet\SavedAddressController::class, 'delete']);
});

// Portfolio
Route::prefix('/portfolio')->group(function () {
    Route::get('/last-week', [\App\Http\Controllers\V1\Wallet\PortfolioController::class, 'getPortfolioLastWeek'])->name('portfolio.get-portfolio-last-week');
    Route::get('/last-24-hours', [\App\Http\Controllers\V1\Wallet\PortfolioController::class, 'getPortfolio24Hours'])->name('portfolio.get-portfolio-24-hours');
});

Route::prefix('/markets')->group(function () {
    Route::get('/', [MarketController::class, 'lists'])->name('markets.list')->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/prices/{marketId}', [MarketController::class, 'prices'])->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/top-traded', [MarketController::class, 'topTraded'])->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/state/{marketId}', [MarketController::class, 'getState'])->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/home', [\App\Http\Controllers\V1\Market\HomeMarketController::class, 'index'])->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/hero', HeroMarketController::class)->name('markets.hero')->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/overview', MarketOverviewController::class)->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/sparklines', MarketSparklineController::class)->name('markets.sparklines')->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/price-votes', [CoinPriceVoteController::class, 'show'])->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::post('/price-votes', [CoinPriceVoteController::class, 'store'])->withoutMiddleware(['auth:sanctum', 'verified'])->middleware('throttle:30,1');
});

// OTC
Route::prefix('/otc')->group(function () {
    Route::post('/buy', [\App\Http\Controllers\V1\OTC\BuyController::class, 'create'])->name('otc.buy')->middleware(['throttle:' . config('bitexroom.otc.buy_attempts.max_attempts') . ',' . config('bitexroom.otc.buy_attempts.minutes'), FinancialTradeBlockMiddleware::class]);
    Route::post('/sell', [\App\Http\Controllers\V1\OTC\SellController::class, 'create'])->name('otc.sell')->middleware(['throttle:' . config('bitexroom.otc.sell_attempts.max_attempts') . ',' . config('bitexroom.otc.sell_attempts.minutes'), FinancialTradeBlockMiddleware::class]);

    Route::get('/fee', [\App\Http\Controllers\V1\OTC\SettingController::class, 'fee'])->withoutMiddleware(['auth:sanctum', 'verified']);

    Route::get('order-histories', [\App\Http\Controllers\V1\OTC\OrderController::class, 'lists']);
});

Route::prefix('authorization')->group(function () {
    Route::post('/otp-code/{action}', [\App\Http\Controllers\V1\Authorization\EmailOTPController::class, 'send'])->middleware(['throttle:1,1', FinancialWithdrawalBlockMiddleware::class]);
});

// Notifications
Route::prefix('notifications')->group(function () {
    Route::get('/', [App\Http\Controllers\V1\User\NotificationController::class, 'index']);
    Route::post('/mark-as-read/all', [App\Http\Controllers\V1\User\NotificationController::class, 'markAsReadAll']);
    Route::post('/{id}/mark-as-read', [App\Http\Controllers\V1\User\NotificationController::class, 'markAsRead']);
    Route::get('/unread', [App\Http\Controllers\V1\User\NotificationController::class, 'unread']);
    Route::get('/count-unread', [App\Http\Controllers\V1\User\NotificationController::class, 'countUnread']);
});
// Tickets
Route::prefix('/tickets')->group(function () {
    Route::post('/', [App\Http\Controllers\V1\User\TicketController::class, 'store']);
    Route::get('/', [App\Http\Controllers\V1\User\TicketController::class, 'index']);
    Route::get('/{ticket}', [App\Http\Controllers\V1\User\TicketController::class, 'show']);
    Route::post('/{ticket}/reply', [App\Http\Controllers\V1\User\TicketController::class, 'reply']);
});


// Spot
Route::prefix('/spot')->group(function () {
    Route::get('/fee', [\App\Http\Controllers\V1\Spot\FeeController::class, '__invoke'])->name('spot.fee')->withoutMiddleware(['auth:sanctum', 'verified']);

    Route::prefix('/orders')->group(function () {
        Route::post('/', [\App\Http\Controllers\V1\Spot\OrderController::class, 'store'])->middleware([FinancialTradeBlockMiddleware::class]);
        Route::get('/', [\App\Http\Controllers\V1\Spot\OrderController::class, 'lists']);
        Route::get('/{order}', [\App\Http\Controllers\V1\Spot\OrderController::class, 'show']);
        Route::post('/cancel/{order}', [\App\Http\Controllers\V1\Spot\OrderController::class, 'cancel']);
    });
    Route::get('/order-books/{marketId}', [\App\Http\Controllers\V1\Spot\OrderController::class, 'getOrderBooks'])->name('spot.order-books')->withoutMiddleware(['auth:sanctum', 'verified']);

    Route::get('/trades/{marketId}/latest', [\App\Http\Controllers\V1\Spot\TradeController::class, 'getLatestMatched'])->withoutMiddleware(['auth:sanctum', 'verified']);
});

// Auto-Trade Bot
Route::prefix('/bot')->name('bot.')->group(function () {
    Route::get('/public-info', [\App\Http\Controllers\Bot\V1\OnboardingController::class, 'publicInfo'])->name('public-info')->withoutMiddleware(['auth:sanctum', 'verified']);
    Route::get('/onboarding', [\App\Http\Controllers\Bot\V1\OnboardingController::class, 'show'])->name('onboarding.show');
    Route::post('/accept-terms', [\App\Http\Controllers\Bot\V1\OnboardingController::class, 'accept'])->name('onboarding.accept');

    Route::get('/wallet', [\App\Http\Controllers\Bot\V1\WalletController::class, 'show'])->name('wallet.show');
    Route::post('/transfer-in', [\App\Http\Controllers\Bot\V1\WalletController::class, 'transferIn'])->name('wallet.transfer-in');
    Route::post('/transfer-out', [\App\Http\Controllers\Bot\V1\WalletController::class, 'transferOut'])->name('wallet.transfer-out');
    Route::get('/wallet/fee', [\App\Http\Controllers\Bot\V1\WalletController::class, 'fee'])->name('wallet.fee');

    Route::get('/settings', [\App\Http\Controllers\Bot\V1\SettingsController::class, 'show'])->name('settings.show');
    Route::patch('/settings', [\App\Http\Controllers\Bot\V1\SettingsController::class, 'update'])->name('settings.update');

    Route::get('/reports/summary',  [\App\Http\Controllers\Bot\V1\ReportController::class, 'summary'])->name('reports.summary');
    Route::get('/reports/per-coin', [\App\Http\Controllers\Bot\V1\ReportController::class, 'perCoin'])->name('reports.per-coin');

    Route::get('/activation-status',            [\App\Http\Controllers\Bot\V1\BotOrderController::class, 'activationStatus'])->name('activation-status');
    Route::get('/allocations',                  [\App\Http\Controllers\Bot\V1\BotOrderController::class, 'allocations'])->name('allocations.index');
    Route::post('/orders/{id}/cancel-preview', [\App\Http\Controllers\Bot\V1\BotOrderController::class, 'cancelPreview'])->name('orders.cancel-preview');
    Route::post('/orders/{id}/cancel',         [\App\Http\Controllers\Bot\V1\BotOrderController::class, 'cancel'])->name('orders.cancel');
});

// Stock Trading
Route::prefix('/stocks')->group(function () {
    // Get user's active contracts
    Route::get('/list', [StockController::class, 'index']);
    Route::get('/contracts', [StockContractController::class, 'index'])
        ->name('stocks.contracts');

    // Stock purchase
    Route::post('/buy', [StockTradeController::class, 'buy'])
        ->name('stocks.buy')
        ->middleware([\App\Http\Middleware\CompleteProfileMiddleware::class]);

    // Stock sale
    Route::post('/contracts/{contractId}/sell', [StockTradeController::class, 'sell'])
        ->name('stocks.sell');

    // Generate contract PDF
    Route::post('/contracts/{contractId}/generate-pdf', [StockContractController::class, 'generatePdf'])
        ->name('stocks.contracts.generate-pdf');
});
