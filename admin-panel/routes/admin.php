<?php

use App\Http\Controllers\Admin\AccountingSsoController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\AdminNotificationController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AdminSecurityController;
use App\Http\Controllers\Admin\FinancialDashboardController;
use App\Http\Controllers\Admin\HomeController;
use App\Http\Controllers\Admin\ProfileController;
use App\Http\Controllers\Admin\ProfileAvatarController;
use App\Http\Controllers\Admin\ReferralCodeController;
use App\Http\Controllers\Admin\SelectsApiController;
use App\Http\Controllers\Admin\SessionController;
use App\Http\Controllers\Deposit\DepositController;
use App\Http\Controllers\Deposit\DepositReportController;
use App\Http\Controllers\Exchange\CurrencyChainController;
use App\Http\Controllers\Exchange\CurrencyController;
use App\Http\Controllers\Exchange\ExchangeWalletController;
use App\Http\Controllers\Exchange\MarketController;
use App\Http\Controllers\Exchange\NodeProviderController;
use App\Http\Controllers\Exchange\RefExchangeController;
use App\Http\Controllers\Exchange\RefExchangeAssetsWithdrawalController;
use App\Http\Controllers\Exchange\RefExchangeSpotOrderController;
use App\Http\Controllers\OTCOrder\OTCOrderController;
use App\Http\Controllers\SpotTrade\SpotTradeController;
use App\Http\Controllers\SpotOrder\SpotOrderController;
use App\Http\Controllers\RolePermission\PermissionController;
use App\Http\Controllers\RolePermission\RoleController;
use App\Http\Controllers\Setting\DockerController;
use App\Http\Controllers\Setting\ExternalSettingController;
use App\Http\Controllers\Setting\InternalSettingController;
use App\Http\Controllers\Setting\ThemeController;
use App\Http\Controllers\Ticket\TicketController;
use App\Http\Controllers\Ticket\TicketReplyController;
use App\Http\Controllers\Transaction\TransactionController;
use App\Http\Controllers\User\InquiryController;
use App\Http\Controllers\User\UserController;
use App\Http\Controllers\User\UserFinancialBlockController;
use App\Http\Controllers\User\UserNoteController;
use App\Http\Controllers\User\UserRegistrationReportController;
use App\Http\Controllers\User\UserSecurityController;
use App\Http\Controllers\User\UserWalletController;
use App\Http\Controllers\Wallet\WalletController;
use App\Http\Controllers\Wallet\LockedBalanceDetailController;
use App\Http\Controllers\Withdrawal\WithdrawalController;
use App\Http\Controllers\Withdrawal\WithdrawalReportController;
use App\Http\Controllers\Stock\StockController;
use App\Http\Controllers\Stock\StockContractController;
use App\Http\Controllers\Setting\SecuritySettingsController;
use App\Http\Controllers\Setting\SpotBotSettingController;
use App\Http\Controllers\ApiSystem\ApiSystemController;
use App\Http\Controllers\ApiSystem\ApiSystemTokenController;
use App\Http\Controllers\Report\AdminActivityController;
use App\Http\Controllers\Report\HdWalletIndexReportController;
use App\Http\Controllers\Report\HdWalletCurrencyController;
use App\Http\Controllers\Wallet\HdWalletImportController;
use App\Http\Controllers\Report\SweeperTransactionLogController;
use App\Http\Controllers\Admin\Bot\BotSettingsController;
use App\Http\Controllers\Admin\Bot\BotSignalController;use App\Http\Controllers\Admin\Bot\BotOrderController;
use App\Http\Controllers\Admin\Bot\BotCurrencyController;
use App\Http\Controllers\Admin\Bot\BotReportController;
use App\Http\Controllers\Admin\Bot\BotSellMigrationController;
use App\Http\Controllers\Admin\Bot\BotWaitingSellsController;
use App\Http\Controllers\Admin\Bot\BotTestLabController;
use App\Http\Controllers\Admin\Bot\BotWalletTransferController;
use App\Http\Controllers\Site\EducationMenuController;

use Illuminate\Support\Facades\Route;

// Routes accessible without 2FA / password renewal: the theme switch, the profile pages (incl. 2FA setup)
// and the way back from an impersonated admin session. Fortify's own 2FA / password
// confirmation / logout routes live outside this file and are not gated either.
Route::post('/set-theme', [ThemeController::class, 'setTheme'])->name('set-theme');
Route::get('/admins/back_to_admin_panel', [AdminController::class, 'back_to_admin_panel'])->name('admin.back_to_admin_panel');

Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
Route::patch('/profile/avatar', [ProfileAvatarController::class, 'update'])->name('profile.avatar.update');
Route::get('/profile/avatar/coins', [ProfileAvatarController::class, 'coins'])->name('profile.avatar.coins');
Route::get('/profile/avatar/preview', [ProfileAvatarController::class, 'preview'])->middleware('throttle:120,1,avatar-preview')->name('profile.avatar.preview');
Route::post('/profile/avatar/generate', [ProfileAvatarController::class, 'generate'])->middleware('throttle:10,1,avatar-generate')->name('profile.avatar.generate');
Route::post('/profile/avatar/upload', [ProfileAvatarController::class, 'upload'])->middleware('throttle:10,1,avatar-upload')->name('profile.avatar.upload');
Route::get('/profile/password', [ProfileController::class, 'passwordEdit'])->name('profile.password.edit');
Route::patch('/profile/update-password', [ProfileController::class, 'passwordUpdate'])->name('profile.password.update');
Route::get('/profile/2fa', [ProfileController::class, 'twoFAEdit'])->name('profile.2fa.edit');

// Everything else requires 2FA to be active (production) and the password not to be overdue for renewal
Route::middleware(['admin.2fa', 'admin.password'])->group(function () {
    Route::get('/users_select', [SelectsApiController::class, 'users'])->name('users.select.index');
    Route::get('/admins_select', [SelectsApiController::class, 'admins'])->name('admins.select.index');

    // Dashboard
    Route::get('/', [HomeController::class, 'index'])->name('dashboard');

    // Dashboard AJAX endpoints
    Route::prefix('dashboard/ajax')->name('dashboard.ajax.')->group(function () {
        Route::get('/users', [HomeController::class, 'getUserStats'])->name('users');
        Route::get('/trading-volume', [HomeController::class, 'getTradingVolume'])->name('trading-volume');
        Route::get('/revenue', [HomeController::class, 'getRevenue'])->name('revenue');
        Route::get('/pending-actions', [HomeController::class, 'getPendingActions'])->name('pending-actions');
        Route::get('/pending-actions/{type}', [HomeController::class, 'getPendingActionItems'])->name('pending-action-items');
        Route::get('/cash-flow', [HomeController::class, 'getCashFlow'])->name('cash-flow');
        Route::get('/top-trading-pairs', [HomeController::class, 'getTopTradingPairs'])->name('top-trading-pairs');
        Route::get('/otc-split', [HomeController::class, 'getOtcSplit'])->name('otc-split');
        Route::get('/user-assets', [HomeController::class, 'getUserAssets'])->name('user-assets');
        Route::get('/financial-summary', [HomeController::class, 'getFinancialSummary'])->name('financial-summary');
    });

    // Financial Dashboard
    Route::get('/financial-dashboard', [FinancialDashboardController::class, 'index'])->name('financial-dashboard');

    // Financial Dashboard AJAX endpoints
    Route::prefix('financial-dashboard/ajax')->name('financial-dashboard.ajax.')->group(function () {
        Route::get('/trade-stats', [FinancialDashboardController::class, 'getTradeStats'])->name('trade-stats');
        Route::get('/revenue-stats', [FinancialDashboardController::class, 'getRevenueStats'])->name('revenue-stats');
        Route::get('/asset-stats', [FinancialDashboardController::class, 'getAssetStats'])->name('asset-stats');
        Route::get('/liability-stats', [FinancialDashboardController::class, 'getLiabilityStats'])->name('liability-stats');
        Route::get('/cash-flow-stats', [FinancialDashboardController::class, 'getCashFlowStats'])->name('cash-flow-stats');
        Route::get('/expense-stats', [FinancialDashboardController::class, 'getExpenseStats'])->name('expense-stats');
        Route::get('/profit-loss-stats', [FinancialDashboardController::class, 'getProfitLossStats'])->name('profit-loss-stats');
        Route::get('/stock-purchase-stats', [FinancialDashboardController::class, 'getStockPurchaseStats'])->name('stock-purchase-stats');
        Route::get('/stock-purchase-export', [FinancialDashboardController::class, 'exportStockPurchases'])->name('stock-purchase-export');
    });

    Route::get('/accounting/sso', [AccountingSsoController::class, 'login'])
        ->name('accounting.sso')
        ->can('accounting.login');

    // *********ADMIN*********//
    Route::prefix('admins')->group(function () {
        Route::get('/', [AdminController::class, 'index'])->name('admin.index')->can('admin.index');
        Route::get('/create', [AdminController::class, 'create'])->name('admin.create')->can('admin.create');
        Route::post('/', [AdminController::class, 'store'])->name('admin.store')->can('admin.create');
        Route::get('/{admin}/edit', [AdminController::class, 'edit'])->name('admin.edit')->can('admin.edit');
        Route::patch('/{admin}', [AdminController::class, 'update'])->name('admin.update')->can('admin.edit');
        Route::get('/{admin}/toggle', [AdminController::class, 'toggle'])->name('admin.toggle')->can('admin.toggle');
        Route::get('/{admin}/update-password', [AdminSecurityController::class, 'passwordEdit'])->name('admin.password.edit')->can('admin.edit');
        Route::patch('/{admin}/update-password', [AdminSecurityController::class, 'passwordUpdate'])->name('admin.password.update')->can('admin.edit');
        Route::patch('/{admin}/2fa', [AdminSecurityController::class, 'twoFAEdit'])->name('admin.2fa.edit')->can('admin.edit');

        Route::get('/{admin}/login_as_admin', [AdminController::class, 'login_as_admin'])->name('admin.login_as_admin')->can('admin.login-as-admin');
        Route::get('/{admin}/session', [SessionController::class, 'index'])->name('session.index')->can('session.index');

        Route::delete('/{admin}/sessions/{session}', [SessionController::class, 'destroy'])->name('session.destroy')->can('session.destroy');
        Route::delete('/{admin}/sessions/purge/all', [SessionController::class, 'purge'])->name('session.purge')->can('session.destroy');
        Route::delete('/{admin}/sessions/purge/expired', [SessionController::class, 'destroyExpired'])->name('session.destroy-expired')->can('session.destroy');

        Route::get('/notifications', [AdminNotificationController::class, 'index'])->name('admin.notifications.index')->can('notifications');
        Route::patch('/notifications/mark-read/{id}', [AdminNotificationController::class, 'markAsRead'])->name('admin.notifications.mark-read')->can('notifications');
        Route::get('/notifications/mark-all-read', [AdminNotificationController::class, 'markAllAsRead'])->name('admin.notifications.mark-all-read')->can('notifications');
        Route::delete('admin/notifications/destroyAll', [AdminNotificationController::class, 'destroyAll'])->name('admin.admin.notifications.destroyAll')->can('notifications');
    });

    Route::resource('/tickets', TicketController::class)->except(['ticket']);
    Route::prefix('tickets')->name('ticket.')->group(function () {
        Route::get('/{ticket}/replies', [TicketReplyController::class, 'index'])->name('replies.index');
        Route::post('/{ticket}/replies', [TicketReplyController::class, 'store'])->name('replies.store');
        Route::delete('/replies/{reply}', [TicketReplyController::class, 'destroy'])->name('replies.destroy');
    });


    Route::prefix('users')->group(function () {
        Route::get('/', [UserController::class, 'index'])->name('user.index')->can('user.index');
        Route::get('/create', [UserController::class, 'create'])->name('user.create')->can('user.create');
        Route::post('/', [UserController::class, 'store'])->name('user.store')->can('user.create');
        Route::get('/{user}/edit', [UserController::class, 'edit'])->name('user.edit')->can('user.edit');
        Route::patch('/{user}/update', [UserController::class, 'update'])->name('user.update')->can('user.edit');
        Route::patch('/{user}/note', [UserNoteController::class, 'updateNote'])->name('user.update-note')->can('user.edit-note');
        Route::patch('/{user}/toggle-status', [UserController::class, 'suspendUser'])->name('user.toggle-status')->can('user.index');
        Route::patch('/{user}/active-user', [UserController::class, 'activeUser'])->name('user.active-user')->can('user.index');
        Route::patch('/{user}/verify-email', [UserController::class, 'verifyEmail'])->name('user.verify-email')->can('user.index');

        Route::post('excel_export', [UserController::class, 'exportExcel'])->name('user.excel-export')->can('user.index');

        Route::get('/{user}/update-password', [UserSecurityController::class, 'passwordEdit'])->name('user.password.edit');
        Route::patch('/{user}/update-password', [UserSecurityController::class, 'passwordUpdate'])->name('user.password.update');
        Route::get('/{user}/security', [UserSecurityController::class, 'index'])->name('user.security');
        Route::delete('/{user}/sessions/{session}', [UserSecurityController::class, 'destroySession'])->name('user.sessions.destroy')->whereNumber('session');
        Route::delete('/{user}/sessions', [UserSecurityController::class, 'destroySessions'])->name('user.sessions.destroy-all');
        Route::get('/{user}/reset-password', [UserSecurityController::class, 'sendResetLinkEmail'])->name('user.reset-password-email');
        Route::post('/{user}/disable-user-two-factor', [UserSecurityController::class, 'disableTwoFactor'])->name('users.disable-user-two-factor');

        Route::get('/financial-status', [UserFinancialBlockController::class, 'index'])->name('user.financial-status');
        Route::get('/{user}/financial-status', [UserFinancialBlockController::class, 'getBlocks'])->name('user.financial-block.getBlocks');
        Route::post('/{user}/financial-status', [UserFinancialBlockController::class, 'addBlock'])->name('user.financial-block.addBlock');
        Route::delete('/{user}/financial-status/{financialBlock}', [UserFinancialBlockController::class, 'removeBlock'])->name('user.financial-block.deleteBlock');

        Route::get('/financial-status/mass-block', [UserFinancialBlockController::class, 'createMassBlock'])->name('user.financial-block.create-mass-block');
        Route::post('/financial-status/mass-block', [UserFinancialBlockController::class, 'storeMassBlock'])->name('user.financial-block.store-mass-block');

        Route::get('/{user}/wallets', [UserWalletController::class, 'userWallets'])->name('wallet.index')->can('wallet');
        Route::get('/{user}/wallets/{wallet}/{type}', [UserWalletController::class, 'walletDetails'])->name('wallet.detail')->can('wallet');

        Route::get('/{user}/inquiry', [InquiryController::class, 'userDetails'])->name('inquiry.user-details')->can('user.inquiry');

        Route::get('/{user}/login-as-user/', [UserController::class, 'loginAsUser'])->name('user.login-as-user')->can('user.login-as-customer');
    });


    Route::get('/inquiry', [InquiryController::class, 'index'])->name('inquiry.index')->can('user.inquiry');
    Route::post('/inquiry', [InquiryController::class, 'submit'])->name('inquiry.submit')->can('user.inquiry');
    Route::post('/inquiry/create-wallet', [InquiryController::class, 'createWallet'])->name('inquiry.create-wallet')->can('user.inquiry');

    Route::get('/role/{admin}', [AdminRoleController::class, 'edit'])->name('role.user.edit')->can('roles.permissions');
    Route::patch('/role/{admin}', [AdminRoleController::class, 'update'])->name('role.user.update')->can('roles.permissions');
    Route::get('/roles', [RoleController::class, 'index'])->name('role.index')->can('roles.permissions');
    Route::get('/roles/create', [RoleController::class, 'create'])->name('role.create')->can('roles.permissions');
    Route::post('/roles', [RoleController::class, 'store'])->name('role.store')->can('roles.permissions');
    Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->name('role.edit')->can('roles.permissions');
    Route::patch('/roles/{role}', [RoleController::class, 'update'])->name('role.update')->can('roles.permissions');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('role.destroy')->can('roles.permissions');

    Route::get('/permissions', [PermissionController::class, 'index'])->name('permission.index')->can('roles.permissions');
    Route::get('/permissions/{permission}/edit', [PermissionController::class, 'edit'])->name('permission.edit')->can('roles.permissions');
    Route::patch('/permissions/{permission}', [PermissionController::class, 'update'])->name('permission.update')->can('roles.permissions');

    Route::get('/referral-codes', [ReferralCodeController::class, 'index'])->name('referral_code.index')->can('referral_code.index');
    Route::get('/referral-codes/create', [ReferralCodeController::class, 'create'])->name('referral_code.create')->can('referral_code.create');
    Route::get('/referral-codes/{referral_code}', [ReferralCodeController::class, 'showUsage'])->name('referral_code.show')->can('referral_code.index');
    Route::get('/referral-codes/referred-user/{user}/transactions', [ReferralCodeController::class, 'showTransactionsForReferredUser'])->name('referral_code.showTransactionsForReferredUser')->can('referral_code.index');
    Route::post('/referral-codes', [ReferralCodeController::class, 'store'])->name('referral_code.store')->can('referral_code.create');
    Route::get('/referral-codes/{referral_code}/edit', [ReferralCodeController::class, 'edit'])->name('referral_code.edit')->can('referral_code.edit');
    Route::patch('/referral-codes/{referral_code}', [ReferralCodeController::class, 'update'])->name('referral_code.update')->can('referral_code.edit');
    Route::delete('/referral-codes/{referral_code}', [ReferralCodeController::class, 'destroy'])->name('referral_code.destroy')->can('referral_code.edit');

    Route::prefix('exchange')->group(function () {
        Route::get('/currencies', [CurrencyController::class, 'index'])->name('currency.index')->can('currency');
        Route::get('/currencies/create', [CurrencyController::class, 'create'])->name('currency.create')->can('currency');
        Route::post('/currencies', [CurrencyController::class, 'store'])->name('currency.store')->can('currency');
        Route::get('/currencies/{currency}', [CurrencyController::class, 'show'])->name('currency.show')->can('currency');
        Route::get('/currencies/{currency}/edit', [CurrencyController::class, 'edit'])->name('currency.edit')->can('currency');
        Route::patch('/currencies/{currency}', [CurrencyController::class, 'update'])->name('currency.update')->can('currency');
        Route::delete('/currencies/{currency}', [CurrencyController::class, 'destroy'])->name('currency.destroy')->can('currency');

        Route::get('/currencies/{currency}/chains', [CurrencyChainController::class, 'getChains'])->name('currency.chains.edit')->can('currency');
        Route::get('/currencies/{currency}/chains/create', [CurrencyChainController::class, 'createChain'])->name('currency.chains.create')->can('currency');
        Route::post('/currencies/{currency}/chains', [CurrencyChainController::class, 'storeChain'])->name('currency.chains.store')->can('currency');
        Route::patch('/currencies/{currency}/chains', [CurrencyChainController::class, 'updateChains'])->name('currency.chains.update')->can('currency');

        Route::get('/currencies/{currency}/nodeprovider', [NodeProviderController::class, 'edit'])->name('currency.nodeprovider.edit')->can('currency');
        Route::patch('/currencies/{currency}/nodeprovider', [NodeProviderController::class, 'update'])->name('currency.nodeprovider.update')->can('currency');

        Route::get('/markets', [MarketController::class, 'index'])->name('market.index')->can('market');
        Route::get('/markets/create', [MarketController::class, 'create'])->name('market.create')->can('market');
        Route::post('/markets', [MarketController::class, 'store'])->name('market.store')->can('market');
        Route::patch('/markets/bulk-exchange', [MarketController::class, 'bulkUpdateExchange'])->name('market.bulk-exchange')->can('market');
        Route::get('/markets/{market}/edit', [MarketController::class, 'edit'])->name('market.edit')->can('market');
        Route::patch('/markets/{market}', [MarketController::class, 'update'])->name('market.update')->can('market');
        Route::patch('/markets/{market}/toggle-home', [MarketController::class, 'toggleHome'])->name('market.toggle-home')->can('market');
        Route::get('/markets/{market}/min-otc', [MarketController::class, 'getMinOtcAmount'])->name('market.min-otc')->can('market');

        Route::get('/wallets/localWallets', [ExchangeWalletController::class, 'localWallets'])->name('exchange.local-wallet');

        Route::get('/wallets/hotWallets', [ExchangeWalletController::class, 'hotWallets'])->name('exchange.hot-wallet');
        Route::get('/wallets/hotWallets/{walletChain}/balance', [ExchangeWalletController::class, 'hotWalletBalance'])->name('exchange.hot-wallet.balance');
        Route::post('/wallets/refresh-hot-wallet-balance', [ExchangeWalletController::class, 'refreshHotWalletBalance'])->name('refresh.balance');
    });

    Route::prefix('ref-exchanges')->group(function () {
        Route::get('/', [RefExchangeController::class, 'index'])->name('exchange.index')->can('ref-exchanges');
        Route::get('/edit/{id}', [RefExchangeController::class, 'edit'])->name('exchange.ref.edit')->can('ref-exchanges');
        Route::patch('/update/{id}', [RefExchangeController::class, 'update'])->name('exchange.ref.update')->can('ref-exchanges');
        Route::get('/wallets/{exchange}', [RefExchangeController::class, 'exchangeWallets'])->name('exchange.wallet');
        Route::get('/assets-gathering-to-hd-wallet', [RefExchangeAssetsWithdrawalController::class, 'index'])->name('ref-exchange.assets-gathering-to-hd-wallet.index');
        Route::get('/assets-gathering-to-hd-wallet/create', [RefExchangeAssetsWithdrawalController::class, 'create'])->name('ref-exchange.assets-gathering-to-hd-wallet.create');
        Route::post('/assets-gathering-to-hd-wallet/', [RefExchangeAssetsWithdrawalController::class, 'store'])->name('ref-exchange.assets-gathering-to-hd-wallet.store');
        Route::get('/assets-gathering-to-hd-wallet/pending-withdrawal/', [RefExchangeAssetsWithdrawalController::class, 'getPendingRefExchangeWithdrawal'])->name('ref-exchange.assets-gathering-to-hd-wallet.pending-withdrawal');
        Route::post('/assets-gathering-to-hd-wallet/bulk-aggregate/', [RefExchangeAssetsWithdrawalController::class, 'bulkAggregate'])->name('ref-exchange.assets-gathering-to-hd-wallet.bulk-aggregate');

        // Currency withdrawal settings routes
        Route::patch('/currency/{currencyId}/withdrawal-settings', [RefExchangeAssetsWithdrawalController::class, 'updateCurrencyWithdrawalSettings'])->name('ref-exchange.currency.withdrawal-settings.update');
        Route::post('/currency/withdrawal-settings/bulk', [RefExchangeAssetsWithdrawalController::class, 'bulkUpdateCurrencyWithdrawalSettings'])->name('ref-exchange.currency.withdrawal-settings.bulk-update');
        Route::post('/currency/{currencyId}/toggle-withdrawal', [RefExchangeAssetsWithdrawalController::class, 'toggleCurrencyWithdrawalStatus'])->name('ref-exchange.currency.toggle-withdrawal');

        // Reference exchange spot orders (pending / finished / cancel)
        Route::get('/spot-orders', [RefExchangeSpotOrderController::class, 'index'])->name('ref-exchange.spot-orders.index')->can('ref-exchanges');
        Route::get('/spot-orders/lookup', [RefExchangeSpotOrderController::class, 'lookup'])->name('ref-exchange.spot-orders.lookup')->can('ref-exchanges');
        Route::post('/spot-orders/cancel', [RefExchangeSpotOrderController::class, 'cancel'])->name('ref-exchange.spot-orders.cancel')->can('ref-exchanges');
    });

    Route::prefix('transactions')->group(function () {
        Route::get('/', [TransactionController::class, 'index'])->name('transaction.index')->can('transaction');
        Route::get('/excel-export', [TransactionController::class, 'excelExport'])->name('transaction.excel-export')->can('transaction');
        Route::post('/{transaction}/notes', [TransactionController::class, 'updateNote'])->name('transaction.notes.update');
    });

    Route::prefix('otc_orders')->group(function () {
        Route::get('/', [OTCOrderController::class, 'index'])->name('otc_orders.index')->can('otc_order');
        Route::get('/excel-export', [OTCOrderController::class, 'excelExport'])->name('otc_orders.excel-export')->can('otc_order');
        Route::post('/{otcOrderId}/trigger-ref-exchange-sell', [OTCOrderController::class, 'triggerRefExchangeSell'])->name('otc_orders.trigger-ref-exchange-sell')->can('otc_order');
        Route::post('/{otcOrderId}/reset-ref-exchange-sell', [OTCOrderController::class, 'resetRefExchangeSellStatus'])->name('otc_orders.reset-ref-exchange-sell')->can('otc_order');
        Route::post('/{otcOrder}/notes', [OTCOrderController::class, 'updateNote'])->name('otc_orders.notes.update');
    });

    Route::prefix('spot')->group(function () {
        Route::get('/trades', [SpotTradeController::class, 'index'])->name('spot_trades.index')->can('spot');
        Route::post('/trades/excel-export', [SpotTradeController::class, 'excelExport'])->name('spot_trade.excel-export')->can('spot');
        Route::post('/trades/{spotTrade}/notes', [SpotTradeController::class, 'updateNote'])->name('spot_trades.notes.update');
        Route::post('/trades/{spotTradeId}/trigger-ref-exchange-sell', [SpotTradeController::class, 'triggerRefExchangeSell'])->name('spot_trades.trigger-ref-exchange-sell');
        Route::post('/trades/{spotTradeId}/reset-ref-exchange-sell', [SpotTradeController::class, 'resetRefExchangeSellStatus'])->name('spot_trades.reset-ref-exchange-sell');

        Route::get('/orders', [SpotOrderController::class, 'index'])->name('spot_orders.index')->can('spot');
        Route::post('/orders/excel-export', [SpotOrderController::class, 'excelExport'])->name('spot_orders.excel-export')->can('spot');
        Route::post('/orders/{spotOrder}/cancel', [SpotOrderController::class, 'cancelOrder'])->name('spot_orders.cancel')->can('spot');
        Route::post('/orders/cancel-all-open', [SpotOrderController::class, 'cancelAllOpenOrders'])->name('spot_orders.cancel-all-open')->can('spot');
    });

    Route::prefix('deposits')->group(function () {
        Route::get('/', [DepositController::class, 'index'])->name('deposit.index')->can('deposit');
        Route::post('/excel-export', [DepositController::class, 'excelExport'])->name('deposit.excel-export')->can('deposit');
        Route::post('/{deposit}/approve', [DepositController::class, 'approve'])->name('deposit.approve')->can('deposit');
        Route::get('/{deposit}/reference-price', [DepositController::class, 'referencePrice'])->name('deposit.reference-price')->can('deposit');
        Route::post('/{deposit}/price', [DepositController::class, 'setPrice'])->name('deposit.set-price')->can('deposit');
    });

    Route::prefix('withdrawal')->group(function () {
        Route::get('/', [WithdrawalController::class, 'index'])->name('withdrawal.index')->can('withdrawal');
        Route::get('/check-withdrawal/{withdrawal}', [WithdrawalController::class, 'checkWithdrawal'])->name('withdrawal.check-withdrawal')->can('withdrawal');
        Route::get('/{withdraw}/confirm', [WithdrawalController::class, 'confirmWithdrawal'])->name('withdrawal.confirm-withdrawal')->can('withdrawal');
        Route::get('/{withdraw}/cancel', [WithdrawalController::class, 'cancelWithdrawal'])->name('withdrawal.cancel-withdrawal')->can('withdrawal');
        Route::get('/excel-export', [WithdrawalController::class, 'excelExport'])->name('withdrawal.excel-export')->can('withdrawal');
        Route::post('/{withdrawal}/redispatch-job', [WithdrawalController::class, 'redispatchWithdrawalJob'])->name('withdrawal.redispatch-job')->can('withdrawal');
        Route::post('/{withdrawal}/cancel-queued', [WithdrawalController::class, 'cancelQueuedWithdrawal'])->name('withdrawal.cancel-queued')->can('withdrawal');
    });

    Route::get('/internal-settings', [InternalSettingController::class, 'index'])->name('internal.setting.index')->can('setting.int.index');
    Route::post('/internal-settings/update-permissions', [InternalSettingController::class, 'updatePermissions'])->name('setting.int.update-permissions')->can('setting.int.index');
    Route::post('/internal-settings/update-otc-commission', [InternalSettingController::class, 'updateOTCCommission'])->name('setting.int.update-otc-commission')->can('setting.int.index');
    Route::post('/internal-settings/update-spot-commission', [InternalSettingController::class, 'updateSpotCommission'])->name('setting.int.update-spot-commission')->can('setting.int.index');

    Route::post('/internal-settings/update-referral-setting', [InternalSettingController::class, 'updateReferralSetting'])->name('setting.int.update-referral-setting')->can('setting.int.index');
    Route::post('/internal-settings/update-exchange-withdrawal-setting', [InternalSettingController::class, 'updateExchangeWithdrawalSetting'])->name('setting.int.update-exchange-withdrawal-setting')->can('setting.int.index');
    Route::post('/internal-settings/update-spot-settings', [InternalSettingController::class, 'updateSpotSettings'])->name('setting.int.update-spot-settings')->can('setting.int.index');
    Route::post('/internal-settings/update-otc-settings', [InternalSettingController::class, 'updateOtcSettings'])->name('setting.int.update-otc-settings')->can('setting.int.index');
    Route::post('/internal-settings/update-withdrawal-settings', [InternalSettingController::class, 'updateWithdrawalSettings'])->name('setting.int.update-withdrawal-settings')->can('setting.int.index');
    Route::post('/internal-settings/update-deposit-settings', [InternalSettingController::class, 'updateDepositSettings'])->name('setting.int.update-deposit-settings')->can('setting.int.index');

    Route::get('/external-settings', [ExternalSettingController::class, 'index'])->name('external-setting.index')->can('setting.ext.index');
    Route::post('/external-settings/update-ref-address', [ExternalSettingController::class, 'updateRefAddress'])->name('setting.ext.update-ref-address')->can('setting.ext.index');

    Route::get('/security-settings', [SecuritySettingsController::class, 'index'])->name('security-settings.index')->can('security-settings');
    Route::post('/security-settings/revoke-idle-sessions', [SecuritySettingsController::class, 'revokeIdleSessions'])->name('security-settings.revoke-idle-sessions')->can('security-settings');
    Route::post('/security-settings/force-admin-credential-reset', [SecuritySettingsController::class, 'forceAdminCredentialReset'])->name('security-settings.force-admin-credential-reset')->can('security-settings');

    Route::get('/docker', [DockerController::class, 'index'])->name('docker.index')->can('setting.int.index');
    Route::post('/docker/restart-exchange-listen', [DockerController::class, 'restartExchangeListen'])->name('docker.restart-exchange-listen')->can('setting.int.index');
    Route::get('/docker/container-status', [DockerController::class, 'getContainerStatus'])->name('docker.container-status')->can('setting.int.index');
    Route::get('/docker/exchange-listen-logs', [DockerController::class, 'getExchangeListenLogs'])->name('docker.exchange-listen-logs')->can('setting.int.index');
    Route::get('/docker/debug-paths', [DockerController::class, 'debugDockerPaths'])->name('docker.debug-paths')->can('setting.int.index');

    // Sweeper Containers Management
    Route::get('/docker/sweeper-status', [DockerController::class, 'getSweeperContainersStatus'])->name('docker.sweeper-status')->can('sweeper.management');
    Route::post('/docker/sweeper-start', [DockerController::class, 'startSweeperContainers'])->name('docker.sweeper-start')->can('sweeper.management');
    Route::post('/docker/sweeper-stop', [DockerController::class, 'stopSweeperContainers'])->name('docker.sweeper-stop')->can('sweeper.management');

    # *********SPOT BOT SETTINGS*********#
    Route::prefix('bot')->group(function () {
        Route::get('/settings', [SpotBotSettingController::class, 'index'])->name('setting.spot-bot.index')->can('setting.int.index');
        Route::post('/settings/bulk-interval', [SpotBotSettingController::class, 'bulkUpdateInterval'])->name('setting.spot-bot.bulk-interval')->can('setting.int.index');
        Route::post('/settings/bulk-disable', [SpotBotSettingController::class, 'bulkDisable'])->name('setting.spot-bot.bulk-disable')->can('setting.int.index');
        Route::post('/settings/bulk-activate', [SpotBotSettingController::class, 'bulkActivate'])->name('setting.spot-bot.bulk-activate')->can('setting.int.index');
        Route::post('/settings/cancel-inactive-orders', [SpotBotSettingController::class, 'cancelInactiveOrders'])->name('setting.spot-bot.cancel-inactive-orders')->can('setting.int.index');
        Route::post('/settings/{currency}/cancel-orders', [SpotBotSettingController::class, 'cancelOrders'])->name('setting.spot-bot.cancel-orders')->can('setting.int.index');
        Route::get('/settings/{currency}/edit', [SpotBotSettingController::class, 'edit'])->name('setting.spot-bot.edit')->can('setting.int.index');
        Route::put('/settings/{currency}', [SpotBotSettingController::class, 'update'])->name('setting.spot-bot.update')->can('setting.int.index');
    });

    Route::prefix('wallet')->group(function () {
        Route::get('increase-credit', [WalletController::class, 'increaseCreditForm'])->name('wallet.increase-credit.form')->can('wallet');
        Route::post('increase-credit', [WalletController::class, 'increaseCredit'])->name('wallet.increase-credit')->can('wallet');
        Route::get('decrease-credit', [WalletController::class, 'decreaseCreditForm'])->name('wallet.decrease-credit.form')->can('wallet');
        Route::post('decrease-credit', [WalletController::class, 'decreaseCredit'])->name('wallet.decrease-credit')->can('wallet');
        Route::get('{wallet}/user/{user}/block-balance', [WalletController::class, 'blockBalanceForm'])->name('wallet.block-balance.form')->can('wallet');
        Route::post('{wallet}/block-balance', [WalletController::class, 'blockBalance'])->name('wallet.block-balance')->can('wallet');
        Route::get('{wallet}/user/{user}/unblock-balance', [WalletController::class, 'unblockBalanceForm'])->name('wallet.unblock-balance.form')->can('wallet');
        Route::post('{wallet}/unblock-balance', [WalletController::class, 'unblockBalance'])->name('wallet.unblock-balance')->can('wallet');
        Route::get('{user}/{wallet}/refresh', [WalletController::class, 'refresh'])->name('wallet.refresh');
        Route::get('{user}/chain/{walletChain}/refresh', [WalletController::class, 'refreshByChain'])->name('wallet.refresh-by-chain');
        Route::post('generate-address', [WalletController::class, 'generateAddressFromHdWallet'])->name('wallet.generate-address')->can('wallet');
        Route::post('refresh-hot-wallet-addresses', [WalletController::class, 'refreshHotWalletAddresses'])->name('wallet.refresh-hot-wallet-addresses')->can('wallet');
        Route::post('create-wallet-chains', [WalletController::class, 'createWalletChains'])->name('wallet.create-chains')->can('wallet');
    });

    // HD Wallet Balance management
    Route::prefix('hd-wallet')->group(function () {
        Route::get('index', [HdWalletIndexReportController::class, 'index'])->name('hd-wallet.index')->can('hd_wallet');
        Route::post('balance-data', [HdWalletIndexReportController::class, 'getBalanceData'])->name('hd-wallet.balance-data')->can('hd_wallet');
        Route::post('currency-chains', [HdWalletIndexReportController::class, 'getCurrencyChains'])->name('hd-wallet.currency-chains')->can('hd_wallet');
        Route::post('export-excel', [HdWalletIndexReportController::class, 'exportExcel'])->name('hd-wallet.export-excel')->can('hd_wallet');
        Route::post('query-blockchain', [HdWalletIndexReportController::class, 'queryBlockchainBalance'])->name('hd-wallet.query-blockchain')->can('hd_wallet');
        Route::post('sweep-selected', [HdWalletIndexReportController::class, 'sweepSelectedIndices'])->name('hd-wallet.sweep-selected')->can('hd_wallet');
        Route::post('fund-selected', [HdWalletIndexReportController::class, 'fundSelectedIndices'])->name('hd-wallet.fund-selected')->can('hd_wallet');
        Route::post('estimate-gas-funding', [HdWalletIndexReportController::class, 'estimateGasFunding'])->name('hd-wallet.estimate-gas-funding')->can('hd_wallet');
        Route::get('sweeper-wallets', [HdWalletIndexReportController::class, 'getSweeperWallets'])->name('hd-wallet.sweeper-wallets')->can('hd_wallet');
        Route::post('start-sync', [HdWalletIndexReportController::class, 'startSync'])->name('hd-wallet.start-sync')->can('hd_wallet');
        Route::get('sync-progress/{syncId}', [HdWalletIndexReportController::class, 'getSyncProgress'])->name('hd-wallet.sync-progress')->can('hd_wallet');

        Route::get('currencies', [HdWalletCurrencyController::class, 'index'])->name('hd-wallet.currencies')->can('hd_wallet');
        Route::post('currencies/create', [HdWalletCurrencyController::class, 'create'])->name('hd-wallet.currencies.create')->can('hd_wallet');
        Route::post('currencies/update', [HdWalletCurrencyController::class, 'update'])->name('hd-wallet.currencies.update')->can('hd_wallet');
        Route::post('currencies/delete', [HdWalletCurrencyController::class, 'destroy'])->name('hd-wallet.currencies.delete')->can('hd_wallet');

        Route::get('wallets', [HdWalletImportController::class, 'index'])->name('hd-wallet.wallets')->can('import-hd-wallet');
        Route::post('wallets/import', [HdWalletImportController::class, 'store'])->name('hd-wallet.wallets.import')->can('import-hd-wallet')->middleware('throttle:5,1');

        Route::get('sweeper-transactions', [SweeperTransactionLogController::class, 'index'])->name('hd-wallet.sweeper-transactions')->can('hd_wallet');
        Route::post('sweeper-transactions/sync', [SweeperTransactionLogController::class, 'sync'])->name('hd-wallet.sweeper-transactions.sync')->can('hd_wallet');
        Route::post('sweeper-transactions/create-accounting', [SweeperTransactionLogController::class, 'createAccountingTransactions'])->name('hd-wallet.sweeper-transactions.create-accounting')->can('hd_wallet');
        Route::post('sweeper-transactions/{sweeperTransaction}/create-accounting', [SweeperTransactionLogController::class, 'createAccountingTransaction'])->name('hd-wallet.sweeper-transactions.create-accounting-one')->can('hd_wallet');
    });


    Route::prefix('locked-balances')->group(function () {
        Route::get('/', [LockedBalanceDetailController::class, 'index'])->name('locked-balance.index')->can('wallet');
    });

    Route::prefix('admin-activity')->group(function () {
        Route::get('/', [AdminActivityController::class, 'index'])->name('admin-activity.index')->can('admin-activity');
        Route::get('/excel-export', [AdminActivityController::class, 'excelExport'])->name('admin-activity.excel-export')->can('admin-activity');
    });

    Route::prefix('report')->group(function () {
        Route::get('deposit', [DepositReportController::class, 'index'])->name('report.deposit')->can('report');
        Route::get('withdrawal', [WithdrawalReportController::class, 'index'])->name('report.withdrawal')->can('report');
        Route::get('user-registration-report', [UserRegistrationReportController::class, 'index'])->name('report.getUserRegistrationState')->can('user.index');
        Route::get('user-registration-report/month', [UserRegistrationReportController::class, 'getUserRegistrationState'])->name('report.getUserRegistrationState.month')->can('user.index');
        Route::get('ref-exchange/bought-history', [RefExchangeController::class, 'boughtHistory'])->name('report.ref-exchange.bought-history')->can('report');
    });

    // *********STOCKS*********//
    Route::prefix('stocks')->group(function () {
        Route::get('/', [StockController::class, 'index'])->name('stock.index')->can('stock');
        Route::get('/create', [StockController::class, 'create'])->name('stock.create')->can('stock');
        Route::post('/', [StockController::class, 'store'])->name('stock.store')->can('stock');
        Route::get('/{stock}', [StockController::class, 'show'])->name('stock.show')->can('stock');
        Route::get('/{stock}/edit', [StockController::class, 'edit'])->name('stock.edit')->can('stock');
        Route::patch('/{stock}', [StockController::class, 'update'])->name('stock.update')->can('stock');
        Route::delete('/{stock}', [StockController::class, 'destroy'])->name('stock.destroy')->can('stock');
    });

    // *********STOCK CONTRACTS*********//
    Route::prefix('stock-contracts')->group(function () {
        Route::get('/', [StockContractController::class, 'index'])->name('stock-contract.index')->can('stock');
        Route::get('/create', [StockContractController::class, 'create'])->name('stock-contract.create')->can('stock');
        Route::post('/', [StockContractController::class, 'store'])->name('stock-contract.store')->can('stock');
        Route::get('/{stockContract}', [StockContractController::class, 'show'])->name('stock-contract.show')->can('stock');
        Route::get('/{stockContract}/edit', [StockContractController::class, 'edit'])->name('stock-contract.edit')->can('stock');
        Route::patch('/{stockContract}', [StockContractController::class, 'update'])->name('stock-contract.update')->can('stock');
        Route::post('/{stockContract}/regenerate-pdf', [StockContractController::class, 'generateContractPdfIfNotExists'])->name('stock-contract.regenerate-pdf')->can('stock');
    });

    //     *********API SYSTEMS*********//
    Route::prefix('api-systems')->group(function () {        Route::get('/', [ApiSystemController::class, 'index'])->name('api-system.index')->can('api-system');
        Route::get('/create', [ApiSystemController::class, 'create'])->name('api-system.create')->can('api-system');
        Route::post('/', [ApiSystemController::class, 'store'])->name('api-system.store')->can('api-system');
        Route::get('/{system}', [ApiSystemController::class, 'show'])->name('api-system.show')->can('api-system');
        Route::get('/{system}/edit', [ApiSystemController::class, 'edit'])->name('api-system.edit')->can('api-system');
        Route::patch('/{system}', [ApiSystemController::class, 'update'])->name('api-system.update')->can('api-system');
        Route::patch('/{system}/toggle-status', [ApiSystemController::class, 'toggleStatus'])->name('api-system.toggle-status')->can('api-system');
        Route::delete('/{system}', [ApiSystemController::class, 'destroy'])->name('api-system.destroy')->can('api-system');
        Route::get('/statistics/overview', [ApiSystemController::class, 'statistics'])->name('api-system.statistics')->can('api-system');

        // API System Tokens
        Route::prefix('{system}/tokens')->group(function () {
            Route::get('/', [ApiSystemTokenController::class, 'index'])->name('api-system.tokens.index')->can('api-system');
            Route::get('/create', [ApiSystemTokenController::class, 'create'])->name('api-system.tokens.create')->can('api-system');
            Route::post('/', [ApiSystemTokenController::class, 'store'])->name('api-system.tokens.store')->can('api-system');
            Route::get('/{token}', [ApiSystemTokenController::class, 'show'])->name('api-system.tokens.show')->can('api-system');
            Route::get('/{token}/edit', [ApiSystemTokenController::class, 'edit'])->name('api-system.tokens.edit')->can('api-system');
            Route::patch('/{token}', [ApiSystemTokenController::class, 'update'])->name('api-system.tokens.update')->can('api-system');
            Route::post('/{token}/toggle-status', [ApiSystemTokenController::class, 'toggleStatus'])->name('api-system.tokens.toggle-status')->can('api-system');
            Route::post('/{token}/regenerate', [ApiSystemTokenController::class, 'regenerate'])->name('api-system.tokens.regenerate')->can('api-system');
            Route::delete('/{token}', [ApiSystemTokenController::class, 'destroy'])->name('api-system.tokens.destroy')->can('api-system');
            Route::get('/{token}/usage-stats', [ApiSystemTokenController::class, 'getUsageStats'])->name('api-system.tokens.usage-stats')->can('api-system');
        });
    });

    // *********AUTO-TRADE BOT*********//
    Route::prefix('auto-trade')->name('bot.')->can('bot-management')->group(function () {
        // Settings (singleton)
        Route::get('/settings', [BotSettingsController::class, 'index'])->name('settings.index');
        Route::patch('/settings', [BotSettingsController::class, 'update'])->name('settings.update');

        // Signals CRUD
        Route::get('/signals', [BotSignalController::class, 'index'])->name('signal.index');
        Route::post('/signals/reorder', [BotSignalController::class, 'reorder'])->name('signal.reorder');
        Route::get('/signals/create', [BotSignalController::class, 'create'])->name('signal.create');
        Route::post('/signals', [BotSignalController::class, 'store'])->name('signal.store');
        Route::get('/signals/{botSignal}/edit', [BotSignalController::class, 'edit'])->name('signal.edit');
        Route::patch('/signals/{botSignal}', [BotSignalController::class, 'update'])->name('signal.update');
        Route::patch('/signals/{botSignal}/quick-update', [BotSignalController::class, 'quickUpdate'])->name('signal.quick-update');
        Route::delete('/signals/{botSignal}', [BotSignalController::class, 'destroy'])->name('signal.destroy');
        Route::patch('/signals/{botSignal}/toggle-status', [BotSignalController::class, 'toggleStatus'])->name('signal.toggle-status');

        // Orders (read-only)
        Route::get('/orders', [BotOrderController::class, 'index'])->name('order.index');
        Route::get('/orders/user/{user}', [BotOrderController::class, 'userShow'])->name('order.user');
        Route::post('/orders/user/{user}/toggle-auto-trade', [BotOrderController::class, 'toggleAutoTrade'])->name('order.user.toggle');
        Route::post('/orders/user/{user}/cancel-all-preview', [BotOrderController::class, 'cancelAllPreview'])->name('order.user.cancel-all-preview');
        Route::post('/orders/user/{user}/cancel-all', [BotOrderController::class, 'cancelAll'])->name('order.user.cancel-all');
        Route::post('/orders/user/{user}/buy-preview', [BotOrderController::class, 'buyPreview'])->name('order.user.buy-preview');
        Route::post('/orders/user/{user}/buy', [BotOrderController::class, 'buy'])->name('order.user.buy');
        Route::get('/orders/user/{user}/buy-attempts', [BotOrderController::class, 'buyAttempts'])->name('order.user.buy-attempts');
        Route::get('/orders/{botOrder}', [BotOrderController::class, 'show'])->name('order.show');
        Route::patch('/orders/{botOrder}/description', [BotOrderController::class, 'updateDescription'])->name('order.update-description');
        Route::post('/orders/{botOrder}/cancel-preview', [BotOrderController::class, 'cancelPreview'])->name('order.cancel-preview');
        Route::post('/orders/{botOrder}/cancel', [BotOrderController::class, 'cancel'])->name('order.cancel');

        // Cancel by coin (across every user's bot orders)
        Route::get('/currencies', [BotCurrencyController::class, 'index'])->name('currency.index');
        Route::get('/currencies/export', [BotCurrencyController::class, 'exportExcel'])->name('currency.excel-export');
        Route::get('/currencies/cancellations/{cancellation}', [BotCurrencyController::class, 'cancellationStatus'])->name('currency.cancellation.status');
        Route::post('/currencies/{currency}/cancel-preview', [BotOrderController::class, 'currencyCancelPreview'])->name('currency.cancel-preview');
        Route::post('/currencies/{currency}/cancel', [BotOrderController::class, 'currencyCancel'])->name('currency.cancel');

        // Move sell tiers from CoinEx to Binance (reference-exchange switch)
        Route::get('/sell-migration', [BotSellMigrationController::class, 'index'])->name('sell-migration.index');
        Route::get('/sell-migration/runs/{migration}', [BotSellMigrationController::class, 'status'])->name('sell-migration.status');
        Route::get('/sell-migration/runs/{migration}/report', [BotSellMigrationController::class, 'report'])->name('sell-migration.report');
        Route::post('/sell-migration/{currency}/preview', [BotOrderController::class, 'sellMigrationPreview'])->name('sell-migration.preview');
        Route::post('/sell-migration/{currency}/start', [BotOrderController::class, 'sellMigrationStart'])->name('sell-migration.start');

        // Sell tiers waiting until Binance's price ceiling allows placing them
        Route::get('/waiting-sells', [BotWaitingSellsController::class, 'index'])->name('waiting-sells.index');
        Route::post('/waiting-sells/auto-place', [BotWaitingSellsController::class, 'toggleAutoPlace'])->name('waiting-sells.auto-place');
        Route::get('/waiting-sells/currencies/{currency}', [BotOrderController::class, 'waitingSellsDetails'])->name('waiting-sells.details');
        Route::post('/waiting-sells/currencies/{currency}/place', [BotOrderController::class, 'waitingSellsPlaceCurrency'])->name('waiting-sells.place-currency');
        Route::post('/waiting-sells/currencies/{currency}/trim', [BotOrderController::class, 'waitingSellsTrimCurrency'])->name('waiting-sells.trim-currency');
        Route::post('/waiting-sells/tiers/{sellOrder}/place', [BotOrderController::class, 'waitingSellsPlaceTier'])->name('waiting-sells.place-tier');

        // Wallet Transfers (deposits/withdrawals between main wallet and bot wallet)
        Route::get('/wallet-transfers', [BotWalletTransferController::class, 'index'])->name('wallet-transfer.index');

        // Reports
        Route::get('/reports', [BotReportController::class, 'index'])->name('report.index');
        Route::get('/reports/export/orders', [BotReportController::class, 'exportOrders'])->name('report.export.orders');
        Route::get('/reports/export/executions', [BotReportController::class, 'exportExecutions'])->name('report.export.executions');
        Route::get('/reports/export/settlements', [BotReportController::class, 'exportSettlements'])->name('report.export.settlements');

        // Test Lab (admin-only dev/QA harness)
        Route::prefix('test-lab')->name('test-lab.')->group(function () {
            Route::get('/',              [BotTestLabController::class, 'index'])->name('index');
            Route::get('/status',        [BotTestLabController::class, 'status'])->name('status');
            Route::post('/start',        [BotTestLabController::class, 'start'])->name('start');
            Route::post('/bump-price',   [BotTestLabController::class, 'bumpPrice'])->name('bump-price');
            Route::post('/set-price',    [BotTestLabController::class, 'setPrice'])->name('set-price');
            Route::post('/sync',         [BotTestLabController::class, 'sync'])->name('sync');
            Route::post('/reset',        [BotTestLabController::class, 'reset'])->name('reset');
        });
    });

    // *********SITE MENUS*********//
    Route::prefix('site-menus')->name('site-menu.')->can('site-menu')->group(function () {
        Route::get('/education', [EducationMenuController::class, 'edit'])->name('education.edit');
        Route::patch('/education', [EducationMenuController::class, 'update'])->name('education.update');
        Route::post('/education/items', [EducationMenuController::class, 'storeItem'])->name('education.items.store');
        Route::post('/education/items/reorder', [EducationMenuController::class, 'reorder'])->name('education.items.reorder');
        Route::patch('/education/items/{item}', [EducationMenuController::class, 'updateItem'])->name('education.items.update');
        Route::delete('/education/items/{item}', [EducationMenuController::class, 'destroyItem'])->name('education.items.destroy');
    });
});
