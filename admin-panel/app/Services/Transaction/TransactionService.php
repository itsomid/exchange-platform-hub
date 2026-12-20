<?php

namespace App\Services\Transaction;

use App\Enums\DepositStatusEnum;
use App\Enums\DepositTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Enums\WithdrawalStatusEnum;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\CurrencyChain;
use App\Models\Deposit;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use App\Models\Withdrawal;
use App\Repositories\Interfaces\WalletRepositoryInterface;

class TransactionService
{
    protected WalletRepositoryInterface $walletRepository;

    public function __construct(WalletRepositoryInterface $walletRepository)
    {
        $this->walletRepository = $walletRepository;
    }

    public function increaseDecreaseAdminWalletCredit(
        int           $userId,
        float         $amount,
        Currency      $currency,
        CurrencyChain $currencyChain,
        string        $type, // INCREASE or DECREASE
        ?string       $transactionHash,
        ?int          $adminId = null,
        ?string       $description = null,
        ?string       $admin_description = null
    ) {
        \DB::transaction(function () use ($userId, $amount, $transactionHash, $currency, $currencyChain, $type, $adminId, $description, $admin_description) {
            // Fetch the wallet
            $exchangeWallet = $this->walletRepository->getExchangeWallet($currency->symbol);
            if (!$exchangeWallet) {
                return redirect()->back()->withErrors(['wallet' => 'کیف پول مورد نظر یافت نشد.']);
            }

            if ($type === TransactionTypeEnum::WITHDRAWAL->value && $exchangeWallet->balance < $amount) {
                throw new \Exception('موجودی کیف پول کافی نیست.');
            }

            if ($type === TransactionTypeEnum::DEPOSIT->value) {

                $deposit = Deposit::create([
                    'user_id' => $userId,
                    'currency_symbol' => $currency->symbol,
                    'currency_chain_id' => $currencyChain->id,
                    'amount' => $amount,
                    'usdt_value' => $amount * $currency->exchangePrice,
                    'address' => null,
                    'transaction_hash' => $transactionHash,
                    'description' => 'Exchange Wallet credit increase by admin: (#' . $adminId . ') ' . Admin::find($adminId)->fullname(),
                    'status' => DepositStatusEnum::CONFIRMED,
                    'type' => DepositTypeEnum::MANUAL_ADMIN,
                ]);
                $this->logTransaction(
                    wallet: $exchangeWallet,
                    amount: $amount,
                    type: TransactionTypeEnum::DEPOSIT->value,
                    adminId: $adminId,
                    depositId: $deposit->id, // No deposit ID for admin direct actions
                    coinPrice: $currency->exchangePrice,
                    description: 'Exchange Wallet credit increase',
                    admin_description: $admin_description
                );
                $exchangeWallet->increment('balance', $amount);
            } else {

                $withdraw = Withdrawal::create([
                    'user_id' => $userId,
                    'currency_symbol' => $currency->symbol,
                    'currency_chain_id' => $currencyChain->id,
                    'amount' => $amount,
                    'usdt_value' => $amount * $currency->exchangePrice,
                    'address' => null,
                    'transaction_hash' => null,
                    'description' => 'Exchange Wallet deduction by admin: (#' . $adminId . ') ' . Admin::find($adminId)->fullname(),
                    'status' => WithdrawalStatusEnum::COMPLETED,
                ]);
                $this->logTransaction(
                    wallet: $exchangeWallet,
                    amount: $amount,
                    type: TransactionTypeEnum::WITHDRAWAL->value,
                    adminId: $adminId,
                    coinPrice: $currency->exchangePrice,
                    withdrawalId: $withdraw->id, // No deposit ID for admin direct actions
                    description: 'Exchange Wallet credit decrease by admin: (#' . $adminId . ') ' . Admin::find($adminId)->fullname(),
                    admin_description: $admin_description
                );

                $exchangeWallet->decrement('balance', $amount);
            }


            // Log the transaction

        });
    }

    /**
     * Transfer funds between exchange wallet and user wallet.
     *
     * @param int $fromUserId
     * @param int $toUserId
     * @param float $amount
     * @param string $currency
     * @param string $type
     * @param string|null $context
     * @param string|null $description
     * @param string|null $admin_description
     * @param int|null $adminId
     * @throws \Exception
     */
    public function transferBetweenWallets(
        int           $fromUserId,
        int           $toUserId,
        float         $amount,
        ?string       $transactionHash,
        Currency      $currency,
        CurrencyChain $currencyChain,
        string        $type,
        ?int          $adminId = null,
        ?string       $description = null,
        ?string       $admin_description = null
    ): void {

        \DB::transaction(function () use ($fromUserId, $toUserId, $amount, $transactionHash, $currency, $currencyChain, $type, $adminId, $description, $admin_description) {
            // Fetch wallets

            $fromWallet = Wallet::firstOrCreate(
                ['user_id' => $fromUserId, 'currency_symbol' => $currency->symbol],
                ['balance' => 0]
            );

            $toWallet = Wallet::firstOrCreate(
                ['user_id' => $toUserId, 'currency_symbol' => $currency->symbol],
                ['balance' => 0]
            );

            // Validate sufficient balance in the wallet
            if ($fromWallet->balance < $amount) {
                if ($fromUserId === 1) {
                    throw new \Exception('موجودی ناکافی کیف پول صرافی برای برداشت.');
                } else {
                    throw new \Exception('موجودی ناکافی کیف پول کاربر برای برداشت.');
                }
            }

            $deposit = Deposit::create([
                'user_id' => $toUserId,
                'currency_symbol' => $currency->symbol,
                'currency_chain_id' => $currencyChain->id,
                'amount' => $amount,
                'usdt_value' => $amount * $currency->exchangePrice,
                'address' => null,
                'transaction_hash' => $transactionHash,
                'confirmed_at' => now(),
                'description' => sprintf(
                    'manual deposit by admin: (#%d) %s: (#%s)',
                    $adminId,
                    $type === TransactionTypeEnum::DEPOSIT->value ? 'to' : 'from',
                    User::find($type === TransactionTypeEnum::DEPOSIT->value ? $toUserId : $fromUserId)->username
                ),
                'status' => DepositStatusEnum::CONFIRMED,
                'type' => DepositTypeEnum::MANUAL_ADMIN,
            ]);

            $withdrawal = Withdrawal::create([
                'user_id' => $fromUserId,
                'currency_symbol' => $currency->symbol,
                'currency_chain_id' => $currencyChain->id,
                'amount' => $amount,
                'usdt_value' => $amount * $currency->exchangePrice,
                'address' => null,
                'transaction_hash' => $transactionHash,
                'confirmed_at' => now(),
                'description' => sprintf(
                    'manual withdrawal by admin: (#%d) %s: (#%s)',
                    $adminId,
                    $type === TransactionTypeEnum::WITHDRAWAL->value ? 'from' : 'to',
                    User::find($type === TransactionTypeEnum::WITHDRAWAL->value ? $fromUserId : $toUserId)->username
                ),
                'status' => WithdrawalStatusEnum::COMPLETED,
            ]);

            $this->logTransaction(
                wallet: $fromWallet,
                amount: -$amount,
                type: TransactionTypeEnum::WITHDRAWAL->value,
                adminId: $adminId,
                withdrawalId: $withdrawal->id, // No deposit ID for admin direct actions
                coinPrice: $currency->exchangePrice,
                description: $description ?? 'Funds withdrawn.',
                admin_description: $admin_description
            );

            $fromWallet->decrement('balance', $amount);


            $this->logTransaction(
                wallet: $toWallet,
                amount: $amount,
                type: TransactionTypeEnum::DEPOSIT->value,
                adminId: $adminId,
                depositId: $deposit->id, // No deposit ID for admin direct actions
                coinPrice: $currency->exchangePrice,
                description: $description ?? 'Funds deposited.',
                admin_description: $admin_description
            );

            $toWallet->increment('balance', $amount);
        });
    }


    /**
     * Log a transaction for a wallet.
     *
     * @param Wallet $wallet
     * @param float $amount
     * @param string $type
     * @param string|null $description
     * @param string|null $admin_description
     * @return void
     */
    private function logTransaction(
        Wallet  $wallet,
        float   $amount,
        string  $type,
        ?int    $adminId,
        ?int    $depositId = null,
        ?int    $withdrawalId = null,
        ?float  $coinPrice = null,
        ?string $description = null,
        ?string $admin_description = null
    ): void {
        Transaction::create([
            'user_id' => $wallet->user_id,
            'admin_id' => $adminId,
            'wallet_id' => $wallet->id,
            'deposit_id' => $depositId,
            'withdrawal_id' => $withdrawalId,
            'amount' => $amount,
            'balance' => $wallet->balance,
            'coin_price' => $coinPrice,
            'type' => $type,
            'subtype' => TransactionSubTypeEnum::MANUAL_ADMIN,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => $description,
            'admin_description' => $admin_description
        ]);
    }


    /**
     * Directly credit or debit a wallet without creating deposit/withdrawal records.
     * Used for chainless currencies (internal assets).
     */
    public function directWalletCredit(
        int      $userId,
        float    $amount,
        Currency $currency,
        string   $type,
        ?int     $adminId = null,
        ?string  $adminDescription = null
    ): void {
        \DB::transaction(function () use ($userId, $amount, $currency, $type, $adminId, $adminDescription) {
            $wallet = Wallet::firstOrCreate(
                ['user_id' => $userId, 'currency_symbol' => $currency->symbol],
                ['balance' => 0]
            );

            if ($type === TransactionTypeEnum::WITHDRAWAL->value && $wallet->balance < $amount) {
                throw new \Exception('موجودی کافی نیست.');
            }

            $balanceBefore = $wallet->balance;

            $type === TransactionTypeEnum::DEPOSIT->value
                ? $wallet->increment('balance', $amount)
                : $wallet->decrement('balance', $amount);

            Transaction::create([
                'user_id'           => $wallet->user_id,
                'admin_id'          => $adminId,
                'wallet_id'         => $wallet->id,
                'deposit_id'        => null,
                'withdrawal_id'     => null,
                'amount'            => $type === TransactionTypeEnum::DEPOSIT->value ? $amount : -$amount,
                'balance'           => $balanceBefore,
                'coin_price'        => $currency->exchangePrice,
                'type'              => $type,
                'subtype'           => TransactionSubTypeEnum::MANUAL_ADMIN,
                'status'            => TransactionStatusEnum::SUCCESS,
                'description'       => "Direct wallet {$type} by admin #{$adminId}",
                'admin_description' => $adminDescription,
            ]);
        });
    }

    //report////
    public function totalTransactionsBasedType(int $userId, string $currencySymbol, array $transactionTypes): float
    {
        // Get the total amount of deposits for the given currency
        $totalTransactions = Transaction::whereIn('type', $transactionTypes)
            ->whereUserId($userId)
            ->whereHas('wallet', function ($query) use ($currencySymbol) {
                $query->where('currency_symbol', $currencySymbol);
            })
            ->sum('amount');

        return abs($totalTransactions);
    }

    public function totalTransactionsValueBasedType(int $userId, string $currencySymbol, array $transactionTypes): float
    {
        // Get the total amount of deposits for the given currency
        $totalTransactions = Transaction::whereIn('type', $transactionTypes)
            ->whereUserId($userId)
            ->whereHas('wallet', function ($query) use ($currencySymbol) {
                $query->where('currency_symbol', $currencySymbol);
            })
            ->sum('amount');

        // Fetch the exchange rate for the currency
        $currency = Currency::where('symbol', $currencySymbol)->first();

        // Calculate the value in USDT
        return abs($totalTransactions * $currency->exchangePrice);
    }
}
