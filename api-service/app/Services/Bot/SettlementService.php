<?php

namespace App\Services\Bot;

use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Exceptions\Bot\SellOrderNotOpenException;
use App\Models\Bot\BotBuyExecution;
use App\Models\Bot\BotGlobalSettings;
use App\Models\Bot\BotSellOrder;
use App\Models\Bot\BotTradeSettlement;
use App\Models\Bot\BotWallet;
use App\Models\ReferralCode;
use App\Models\ReferralCodeUsage;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;

/**
 * Computes net P/L for a sell fill (or a user-initiated cancel), persists a
 * bot_trade_settlements row + the associated `transactions` rows, updates the
 * user's bot_wallets (balance, profit_balance, locked_balance) and marks the
 * bot_sell_orders row as FILLED or CANCELED.
 *
 * All operations run inside a single DB transaction (per plan constraint).
 * Reinvest is intentionally NOT triggered in this phase (D1).
 */
class SettlementService
{
    private const SCALE = 8;

    /**
     * Persist the price that gross_revenue was multiplied from.
     * Rows settled before the column existed stay null and are reconstructed.
     */
    private function storedFillPrice(string $fillPrice): string
    {
        $price = trim($fillPrice);
        if ($price === '' || ! is_numeric($price)) {
            return '0';
        }
        if (stripos($price, 'e') !== false) {
            $price = number_format((float) $price, self::SCALE, '.', '');
        }

        return bcadd($price, '0', self::SCALE);
    }

    /**
     * Lock the tier row and refuse to settle it unless it is still OPEN.
     *
     * Must be a locking read: under REPEATABLE READ a plain refresh() returns
     * the transaction's snapshot, in which a tier already settled by a
     * concurrent transaction can still look OPEN — that is how parallel admin
     * cancel-all runs settled the same tier two or three times.
     */
    private function lockOpenSellOrder(BotSellOrder $sellOrder): void
    {
        $locked = BotSellOrder::whereKey($sellOrder->id)->lockForUpdate()->firstOrFail();

        if ($locked->status !== BotSellOrder::STATUS_OPEN) {
            throw new SellOrderNotOpenException($sellOrder->id, (string) $locked->status);
        }

        $sellOrder->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * Allocate this execution's buy-side exchange fee to the settled amount
     * proportionally, so final PnL reflects both buy and sell exchange fees.
     */
    private function allocatedBuyExchangeFee(BotBuyExecution $execution, string $settledAmount): string
    {
        $totalBuyFee = (string) ($execution->buy_ref_exchange_fee ?? '0');
        $totalFilled = (string) ($execution->filled_amount ?? '0');

        if (
            bccomp($totalBuyFee, '0', self::SCALE) <= 0 ||
            bccomp($totalFilled, '0', self::SCALE) <= 0 ||
            bccomp($settledAmount, '0', self::SCALE) <= 0
        ) {
            return '0';
        }

        return bcdiv(
            bcmul($totalBuyFee, $settledAmount, self::SCALE),
            $totalFilled,
            self::SCALE,
        );
    }

    /**
     * Portion of the execution's originally locked capital (allocated_usdt)
     * that a settled amount represents.
     *
     * When the buy fee is paid in the base currency, filled_amount is net of
     * that fee, so cost_basis (filled_amount * avg_buy_price) is smaller than
     * allocated_usdt. Releasing only cost_basis would strand the fee component
     * in locked_balance forever; releasing the allocated share guarantees the
     * full lock is freed once every tier of the execution settles.
     */
    private function lockedReleaseFor(BotBuyExecution $execution, string $settledAmount, string $fallback): string
    {
        $allocated   = (string) ($execution->allocated_usdt ?? '0');
        $totalFilled = (string) ($execution->filled_amount ?? '0');

        if (
            bccomp($allocated, '0', self::SCALE) <= 0 ||
            bccomp($totalFilled, '0', self::SCALE) <= 0 ||
            bccomp($settledAmount, '0', self::SCALE) <= 0
        ) {
            return $fallback;
        }

        $release = bcdiv(bcmul($allocated, $settledAmount, self::SCALE), $totalFilled, self::SCALE);

        return bccomp($release, $allocated, self::SCALE) > 0 ? $allocated : $release;
    }

    /**
     * Settle a filled sell order.
     */
    public function settleFill(
        BotSellOrder $sellOrder,
        string $filledAmount,
        string $fillPrice,
        string $networkFee = '0',
        string $sellRefExchangeFee = '0',
    ): BotTradeSettlement {
        return DB::transaction(function () use ($sellOrder, $filledAmount, $fillPrice, $networkFee, $sellRefExchangeFee) {
            $this->lockOpenSellOrder($sellOrder);
            $execution = $sellOrder->botBuyExecution()->lockForUpdate()->firstOrFail();
            $userId    = $execution->botOrder->user_id;

            $buyExchangeFeeShare = $this->allocatedBuyExchangeFee($execution, $filledAmount);
            $effectiveExchangeFee = bcadd($sellRefExchangeFee, $buyExchangeFeeShare, self::SCALE);

            $grossRevenue  = bcmul($filledAmount, $fillPrice, self::SCALE);
            $costBasis     = bcmul($filledAmount, (string) $execution->avg_buy_price, self::SCALE);
            $totalFees     = bcadd($networkFee, $effectiveExchangeFee, self::SCALE);
            $grossPnl      = bcsub($grossRevenue, $costBasis, self::SCALE);
            $pnlAfterFees  = bcsub($grossPnl, $totalFees, self::SCALE);

            $performanceFee = '0';
            if (bccomp($pnlAfterFees, '0', self::SCALE) > 0) {
                $pct = (string) BotGlobalSettings::current()->performance_fee_percent;
                $performanceFee = bcdiv(bcmul($pnlAfterFees, $pct, self::SCALE), '100', self::SCALE);
            }
            $netPnl = bcsub($pnlAfterFees, $performanceFee, self::SCALE);

            // Referral: a slice of the exchange's performance fee is routed to the
            // settling user's introducer. This does NOT change the user's net_pnl.
            $referral = $this->resolveReferral($userId, $pnlAfterFees, $performanceFee);

            $settlement = BotTradeSettlement::create([
                'user_id'              => $userId,
                'bot_buy_execution_id' => $execution->id,
                'bot_sell_order_id'    => $sellOrder->id,
                'gross_revenue'        => $grossRevenue,
                'fill_price'           => $this->storedFillPrice($fillPrice),
                'cost_basis'           => $costBasis,
                'network_fee'          => $networkFee,
                'exchange_fee'         => $effectiveExchangeFee,
                'performance_fee'      => $performanceFee,
                'referral_fee'         => $referral['fee'] ?? '0',
                'referral_user_id'     => $referral['introducer']->id ?? null,
                'cancel_fee'           => '0',
                'net_pnl'              => $netPnl,
                'settled_at'           => now(),
            ]);

            $sellOrder->update([
                'status'    => BotSellOrder::STATUS_FILLED,
                'filled_at' => now(),
            ]);

            $this->updateWallet($userId, $execution, $this->lockedReleaseFor($execution, $filledAmount, $costBasis), $netPnl);
            $this->writeTxns($userId, $execution, $networkFee, $buyExchangeFeeShare, $sellRefExchangeFee, $performanceFee, null);
            $this->payReferral($referral, $execution, $userId);

            return $settlement;
        });
    }

    /**
     * Settle a user-initiated cancel. The unsold portion is returned to the
     * wallet at cost_basis (no realized P/L); a cancel_fee is deducted.
     */
    public function settleCancel(
        BotSellOrder $sellOrder,
        string $cancelFee,
        string $cancelReason = BotSellOrder::CANCEL_USER,
    ): BotTradeSettlement {
        return DB::transaction(function () use ($sellOrder, $cancelFee, $cancelReason) {
            $this->lockOpenSellOrder($sellOrder);
            $execution = $sellOrder->botBuyExecution()->lockForUpdate()->firstOrFail();
            $userId    = $execution->botOrder->user_id;

            $costBasis = bcmul((string) $sellOrder->amount_to_sell, (string) $execution->avg_buy_price, self::SCALE);
            // Net P/L on a cancel = -cancel_fee (no gross_revenue, no performance fee).
            $netPnl = bcsub('0', $cancelFee, self::SCALE);

            $settlement = BotTradeSettlement::create([
                'user_id'              => $userId,
                'bot_buy_execution_id' => $execution->id,
                'bot_sell_order_id'    => $sellOrder->id,
                'gross_revenue'        => '0',
                'cost_basis'           => $costBasis,
                'network_fee'          => '0',
                'exchange_fee'         => '0',
                'performance_fee'      => '0',
                'cancel_fee'           => $cancelFee,
                'net_pnl'              => $netPnl,
                'settled_at'           => now(),
            ]);

            $sellOrder->update([
                'status'        => BotSellOrder::STATUS_CANCELED,
                'cancel_reason' => $cancelReason,
                'filled_at'     => null,
            ]);

            $this->updateWallet(
                $userId,
                $execution,
                $this->lockedReleaseFor($execution, (string) $sellOrder->amount_to_sell, $costBasis),
                $netPnl,
            );
            $this->writeTxns($userId, $execution, '0', '0', '0', '0', $cancelFee);

            return $settlement;
        });
    }

    /**
     * Settle a user-initiated cancel where the held coin is market-sold (or
     * priced at the live feed when the global "sell on exchange" flag is off).
     *
     * Differences from settleCancel():
     *   - gross_revenue  = filled_amount * fill_price (real or live-price)
    *   - exchange_fee   = market-sell fee + proportional buy-side fee share
     *   - network_fee    = withdrawal fee for the cheapest chain, in USDT
     *   - performance_fee = max(0, gross_revenue - cost_basis) * perfPct / 100
     *   - net_pnl        = gross_revenue - cost_basis - network - exchange - performance
     *   - locked_balance is released by this tier's share of allocated_usdt (same as settleFill).
     *   - balance += net_pnl (the principal was never deducted from balance at buy time).
     */
    public function settleCancelMarketSell(
        BotSellOrder $sellOrder,
        string $filledAmount,
        string $fillPrice,
        string $networkFee,
        string $sellRefExchangeFee,
        string $perfFeePercent,
        string $cancelReason,
    ): BotTradeSettlement {
        return DB::transaction(function () use ($sellOrder, $filledAmount, $fillPrice, $networkFee, $sellRefExchangeFee, $perfFeePercent, $cancelReason) {
            $this->lockOpenSellOrder($sellOrder);
            $execution = $sellOrder->botBuyExecution()->lockForUpdate()->firstOrFail();
            $userId    = $execution->botOrder->user_id;

            $buyExchangeFeeShare = $this->allocatedBuyExchangeFee($execution, $filledAmount);
            $effectiveExchangeFee = bcadd($sellRefExchangeFee, $buyExchangeFeeShare, self::SCALE);

            $grossRevenue = bcmul($filledAmount, $fillPrice, self::SCALE);
            $costBasis    = bcmul($filledAmount, (string) $execution->avg_buy_price, self::SCALE);

            $grossPnl     = bcsub($grossRevenue, $costBasis, self::SCALE);
            $pnlAfterFees = bcsub(bcsub($grossPnl, $networkFee, self::SCALE), $effectiveExchangeFee, self::SCALE);
            $perfFee      = '0';
            if (bccomp($pnlAfterFees, '0', self::SCALE) > 0) {
                $perfFee = bcdiv(bcmul($pnlAfterFees, $perfFeePercent, self::SCALE), '100', self::SCALE);
            }

            $netPnl = bcsub($pnlAfterFees, $perfFee, self::SCALE);

            $referral = $this->resolveReferral($userId, $pnlAfterFees, $perfFee);

            $settlement = BotTradeSettlement::create([
                'user_id'              => $userId,
                'bot_buy_execution_id' => $execution->id,
                'bot_sell_order_id'    => $sellOrder->id,
                'gross_revenue'        => $grossRevenue,
                'fill_price'           => $this->storedFillPrice($fillPrice),
                'cost_basis'           => $costBasis,
                'network_fee'          => $networkFee,
                'exchange_fee'         => $effectiveExchangeFee,
                'performance_fee'      => $perfFee,
                'referral_fee'         => $referral['fee'] ?? '0',
                'referral_user_id'     => $referral['introducer']->id ?? null,
                'cancel_fee'           => '0',
                'net_pnl'              => $netPnl,
                'settled_at'           => now(),
            ]);

            $sellOrder->update([
                'status'        => BotSellOrder::STATUS_CANCELED,
                'cancel_reason' => $cancelReason,
                'filled_at'     => null,
            ]);

            $this->updateWallet($userId, $execution, $this->lockedReleaseFor($execution, $filledAmount, $costBasis), $netPnl);
            $this->writeTxns($userId, $execution, $networkFee, $buyExchangeFeeShare, $sellRefExchangeFee, $perfFee, null);
            $this->payReferral($referral, $execution, $userId);

            return $settlement;
        });
    }

    /**
     * Refund math for an admin "cancel this coin" run (no network / exchange /
     * cancel fees, no referral):
     *   - in profit: refund = principal + profit − performance_fee
     *   - otherwise: refund = principal (the loss is absorbed by the exchange)
     * With $payProfit = false a tier in profit refunds only its principal and
     * no performance fee is taken.
     * With $deductLoss = true a tier at a loss refunds principal − loss.
     * principal = this tier's share of the locked allocated_usdt.
     * loss = the tier's market loss, whoever bears it.
     *
     * @return array{cost_basis:string, current_value:string, gross_pnl:string, loss:string, performance_fee:string, net_pnl:string, principal:string, refund:string, gross_revenue:string}
     */
    public function currencyCancelBreakdown(BotBuyExecution $execution, string $amount, string $price, string $perfFeePercent, bool $payProfit = true, bool $deductLoss = false): array
    {
        $costBasis    = bcmul($amount, (string) $execution->avg_buy_price, self::SCALE);
        $currentValue = bcmul($amount, $price, self::SCALE);
        $grossPnl     = bcsub($currentValue, $costBasis, self::SCALE);
        $sign         = bccomp($grossPnl, '0', self::SCALE);
        // Whether the market P/L reaches the user, or the tier closes at cost.
        $realized     = $sign > 0 ? $payProfit : ($sign < 0 && $deductLoss);

        $perfFee = $realized && $sign > 0
            ? bcdiv(bcmul($grossPnl, $perfFeePercent, self::SCALE), '100', self::SCALE)
            : '0';
        $netPnl    = $realized ? bcsub($grossPnl, $perfFee, self::SCALE) : '0';
        $principal = $this->lockedReleaseFor($execution, $amount, $costBasis);

        return [
            'cost_basis'      => $costBasis,
            'current_value'   => $currentValue,
            'gross_pnl'       => $grossPnl,
            'loss'            => $sign < 0 ? bcsub('0', $grossPnl, self::SCALE) : '0',
            'performance_fee' => $perfFee,
            'net_pnl'         => $netPnl,
            'principal'       => $principal,
            'refund'          => bcadd($principal, $netPnl, self::SCALE),
            // An absorbed loss (or an unpaid profit) is recorded as if sold at cost.
            'gross_revenue'   => $realized ? $currentValue : $costBasis,
        ];
    }

    /**
     * Settle one OPEN tier canceled by an admin "cancel this coin" run.
     * See currencyCancelBreakdown() for the refund rule.
     *
     * @return array{cost_basis:string, current_value:string, gross_pnl:string, loss:string, performance_fee:string, net_pnl:string, principal:string, refund:string, gross_revenue:string}
     */
    public function settleCurrencyCancel(
        BotSellOrder $sellOrder,
        string $price,
        string $perfFeePercent,
        ?int $cancellationId,
        bool $payProfit = true,
        bool $deductLoss = false,
        string $cancelReason = BotSellOrder::CANCEL_ADMIN_CURRENCY,
    ): array {
        return DB::transaction(function () use ($sellOrder, $price, $perfFeePercent, $cancellationId, $payProfit, $deductLoss, $cancelReason) {
            $sellOrder = BotSellOrder::whereKey($sellOrder->id)->lockForUpdate()->firstOrFail();
            if ($sellOrder->status !== BotSellOrder::STATUS_OPEN) {
                throw new \RuntimeException("Sell order #{$sellOrder->id} is no longer OPEN ({$sellOrder->status}).");
            }

            $execution = $sellOrder->botBuyExecution()->lockForUpdate()->firstOrFail();
            $userId    = $execution->botOrder->user_id;
            $amount    = (string) $sellOrder->amount_to_sell;

            $b = $this->currencyCancelBreakdown($execution, $amount, $price, $perfFeePercent, $payProfit, $deductLoss);

            BotTradeSettlement::create([
                'user_id'              => $userId,
                'bot_buy_execution_id' => $execution->id,
                'bot_sell_order_id'    => $sellOrder->id,
                'gross_revenue'        => $b['gross_revenue'],
                'cost_basis'           => $b['cost_basis'],
                'network_fee'          => '0',
                'exchange_fee'         => '0',
                'performance_fee'      => $b['performance_fee'],
                'referral_fee'         => '0',
                'referral_user_id'     => null,
                'cancel_fee'           => '0',
                'net_pnl'              => $b['net_pnl'],
                'settled_at'           => now(),
            ]);

            $sellOrder->update([
                'status'                       => BotSellOrder::STATUS_CANCELED,
                'cancel_reason'                => $cancelReason,
                'bot_currency_cancellation_id' => $cancellationId,
                'filled_at'                    => null,
            ]);

            $this->updateWallet($userId, $execution, $b['principal'], $b['net_pnl']);
            // The user is not charged exchange fees here, but the exchange paid
            // this tier's share of the buy fee — keep it in the fee ledger.
            $this->writeTxns($userId, $execution, '0', $this->allocatedBuyExchangeFee($execution, $amount), '0', $b['performance_fee'], null);

            return $b;
        });
    }

    /**
     * Wallet update rules:
     *   - Release the settled tier's share of the locked principal from
     *     `locked_balance` (it was reserved as allocated_usdt at buy time).
     *   - balance += net_pnl only.  The principal was never subtracted from `balance`
     *     when buying (only `locked_balance` was incremented), so adding it here would
     *     double-count it and inflate the available balance.
     *   - profit_balance += net_pnl when profitable.
     */
    private function updateWallet(int $userId, BotBuyExecution $execution, string $lockedRelease, string $netPnl): void
    {
        $wallet = BotWallet::where('user_id', $userId)->lockForUpdate()->firstOrFail();

        // Release this tier's share of the locked principal.
        $newLocked = bcsub((string) $wallet->locked_balance, $lockedRelease, self::SCALE);
        if (bccomp($newLocked, '0', self::SCALE) < 0) {
            $newLocked = '0';
        }

        // Only the profit/loss adjusts the total balance; the principal was
        // already counted in balance since it was never deducted at buy time.
        $newBalance = bcadd((string) $wallet->balance, $netPnl, self::SCALE);

        $newProfit = (string) $wallet->profit_balance;
        if (bccomp($netPnl, '0', self::SCALE) > 0) {
            $newProfit = bcadd($newProfit, $netPnl, self::SCALE);
        }

        $wallet->update([
            'balance'        => $newBalance,
            'profit_balance' => $newProfit,
            'locked_balance' => $newLocked,
        ]);
    }

    /**
     * Determine the referral commission owed to the settling user's introducer.
     *
     * The commission is `referral_fee_percent` of the same profit base used for the
     * performance fee (pnlAfterFees) and is capped at the performance fee itself, so
     * it is always carved out of the exchange's take and never touches the user's
     * net_pnl. Returns null (no referral) when the user has no introducer, the rate
     * is zero, there is no positive profit, or the introducer has no USDT wallet.
     *
     * @return array{fee: string, introducer: User, referral_code: ReferralCode, wallet: Wallet}|null
     */
    private function resolveReferral(int $userId, string $pnlAfterFees, string $performanceFee): ?array
    {
        if (bccomp($pnlAfterFees, '0', self::SCALE) <= 0 || bccomp($performanceFee, '0', self::SCALE) <= 0) {
            return null;
        }

        $referralPct = (string) BotGlobalSettings::current()->referral_fee_percent;
        if (bccomp($referralPct, '0', self::SCALE) <= 0) {
            return null;
        }

        $user = User::query()->find($userId);
        if (! $user || ! $user->introducer_code) {
            return null;
        }

        $referralCode = ReferralCode::query()->find($user->introducer_code);
        if (! $referralCode) {
            return null;
        }

        $introducer = User::query()->find($referralCode->user_id);
        if (! $introducer) {
            return null;
        }

        $wallet = Wallet::query()
            ->where('user_id', $introducer->id)
            ->where('currency_symbol', 'USDT')
            ->lockForUpdate()
            ->first();
        if (! $wallet) {
            return null;
        }

        $referralFee = bcdiv(bcmul($pnlAfterFees, $referralPct, self::SCALE), '100', self::SCALE);
        // Never route more than the exchange's own performance-fee take on this settlement.
        if (bccomp($referralFee, $performanceFee, self::SCALE) > 0) {
            $referralFee = $performanceFee;
        }
        if (bccomp($referralFee, '0', self::SCALE) <= 0) {
            return null;
        }

        return [
            'fee'           => $referralFee,
            'introducer'    => $introducer,
            'referral_code' => $referralCode,
            'wallet'        => $wallet,
        ];
    }

    /**
     * Credit the introducer's USDT wallet with the referral commission, record the
     * payout transaction and log the referral-code usage. The commission is funded
     * from the performance fee the Bitexroom USDT wallet was just credited with, so
     * that wallet is debited by the same amount (same pattern as the OTC referral
     * commission).
     *
     * @param  array{fee: string, introducer: User, referral_code: ReferralCode, wallet: Wallet}|null  $referral
     */
    private function payReferral(?array $referral, BotBuyExecution $execution, int $fromUserId): void
    {
        if ($referral === null) {
            return;
        }

        /** @var Wallet $wallet */
        $wallet = $referral['wallet'];
        /** @var User $introducer */
        $introducer = $referral['introducer'];
        /** @var ReferralCode $referralCode */
        $referralCode = $referral['referral_code'];
        $fee = $referral['fee'];

        $wallet->increment('balance', $fee);
        $wallet->refresh();

        $transaction = Transaction::create([
            'user_id'              => $introducer->id,
            'wallet_id'            => $wallet->id,
            'bot_order_id'         => $execution->bot_order_id,
            'bot_buy_execution_id' => $execution->id,
            'balance'              => $wallet->balance,
            'amount'               => $fee,
            'coin_price'           => '1',
            'type'                 => TransactionTypeEnum::REFERRAL,
            'subtype'              => TransactionSubTypeEnum::BOT_REFERRAL_COMMISSION,
            'status'               => TransactionStatusEnum::SUCCESS,
            'description'          => "Bot referral commission (introducer) from bot order #{$execution->bot_order_id}",
        ]);

        ReferralCodeUsage::create([
            'referral_code_id' => $referralCode->id,
            'used_by'          => $fromUserId,
            'transaction_id'   => $transaction->id,
            'type'             => 'introducer',
            'used_at'          => now(),
        ]);

        $exchangeWallet = $this->lockedExchangeUsdtWallet();
        $balanceBefore  = $exchangeWallet->balance;
        $exchangeWallet->decrement('balance', $fee);

        Transaction::create([
            'user_id'              => (int) config('bitexroom.user_id', 1),
            'wallet_id'            => $exchangeWallet->id,
            'bot_order_id'         => $execution->bot_order_id,
            'bot_buy_execution_id' => $execution->id,
            'balance'              => $balanceBefore,
            'amount'               => bcmul($fee, '-1', self::SCALE),
            'coin_price'           => '1',
            'type'                 => TransactionTypeEnum::REFERRAL,
            'subtype'              => TransactionSubTypeEnum::BOT_REFERRAL_COMMISSION,
            'status'               => TransactionStatusEnum::SUCCESS,
            'description'          => "Bot referral commission expense (introducer #{$introducer->id}) from bot order #{$execution->bot_order_id}",
        ]);
    }

    /**
     * Ledger the fees of one settlement. Every fee the user is charged
     * (network / performance / cancel) is the exchange's revenue: the Bitexroom
     * USDT wallet is credited — the user's main wallet never moves here. The
     * ref-exchange trading fee is the exchange's cost and only ledgered.
     */
    private function writeTxns(
        int $userId,
        BotBuyExecution $execution,
        string $networkFee,
        string $buyExchangeFeeShare,
        string $sellExchangeFee,
        string $performanceFee,
        ?string $cancelFee,
    ): void {
        $fees = [
            [TransactionSubTypeEnum::BOT_NETWORK_FEE, $networkFee, 'network'],
            [TransactionSubTypeEnum::BOT_PERFORMANCE_FEE, $performanceFee, 'performance'],
            [TransactionSubTypeEnum::BOT_CANCEL_FEE, $cancelFee ?? '0', 'cancel'],
        ];
        foreach ($fees as [$subtype, $amount, $label]) {
            if (bccomp($amount, '0', self::SCALE) > 0) {
                $this->creditExchangeFee($execution, $amount, $subtype, "Bot {$label} fee from user #{$userId} (bot order #{$execution->bot_order_id})");
            }
        }

        $this->recordExchangeFee($execution, $buyExchangeFeeShare, $sellExchangeFee);
    }

    /**
     * Ledger the ref-exchange trading fee against the Bitexroom user on the
     * wallet of the asset it was paid in (same pattern as ExchangeService
     * REF_EXCHANGE_*_FEE — negative amount, wallet balance untouched).
     *
     * The buy-side share is paid in buy_ref_exchange_fee_currency (stored in
     * USDT terms, converted back at avg_buy_price); the sell-side fee is
     * charged in the quote asset, USDT.
     */
    private function recordExchangeFee(BotBuyExecution $execution, string $buyShareUsdt, string $sellFeeUsdt): void
    {
        $buyCurrency = strtoupper((string) ($execution->buy_ref_exchange_fee_currency ?: 'USDT'));
        $avg         = (string) ($execution->avg_buy_price ?? '0');

        if ($buyCurrency === 'USDT' || bccomp($avg, '0', self::SCALE) <= 0) {
            $this->writeExchangeFeeTxn($execution->bot_order_id, $execution->id, 'USDT', bcadd($buyShareUsdt, $sellFeeUsdt, self::SCALE), '1');

            return;
        }

        $this->writeExchangeFeeTxn($execution->bot_order_id, $execution->id, $buyCurrency, bcdiv($buyShareUsdt, $avg, self::SCALE), $avg);
        $this->writeExchangeFeeTxn($execution->bot_order_id, $execution->id, 'USDT', $sellFeeUsdt, '1');
    }

    /**
     * Ledger the USDT fee of one market sell that closed several tiers at once
     * (admin coin cancel, sell-migration close). Not tied to a single order.
     */
    public function recordAggregatedSellFee(string $feeUsdt, string $description): void
    {
        DB::transaction(fn () => $this->writeExchangeFeeTxn(null, null, 'USDT', $feeUsdt, '1', $description));
    }

    private function writeExchangeFeeTxn(?int $botOrderId, ?int $executionId, string $currency, string $amount, string $coinPrice, ?string $description = null): void
    {
        if (bccomp($amount, '0', self::SCALE) <= 0) {
            return;
        }

        $exchangeUserId = (int) config('bitexroom.user_id', 1);
        $exchangeWallet = Wallet::query()->firstOrCreate(
            ['user_id' => $exchangeUserId, 'currency_symbol' => $currency],
            ['balance' => '0', 'locked_balance' => '0'],
        );
        $exchangeWallet = Wallet::where('id', $exchangeWallet->id)->lockForUpdate()->firstOrFail();

        Transaction::create([
            'user_id'              => $exchangeUserId,
            'wallet_id'            => $exchangeWallet->id,
            'bot_order_id'         => $botOrderId,
            'bot_buy_execution_id' => $executionId,
            'amount'               => bcmul($amount, '-1', self::SCALE),
            'balance'              => $exchangeWallet->balance,
            'coin_price'           => $coinPrice,
            'type'                 => TransactionTypeEnum::BOT,
            'subtype'              => TransactionSubTypeEnum::BOT_EXCHANGE_FEE,
            'status'               => TransactionStatusEnum::SUCCESS,
            'description'          => $description ?? sprintf(
                'Exchange fee %s (%s) paid for bot order #%s',
                $currency,
                formatNumberTrimZeros($amount),
                $botOrderId,
            ),
        ]);
    }

    /** Credit a fee charged to a bot user to the Bitexroom USDT wallet and ledger it there. */
    private function creditExchangeFee(BotBuyExecution $execution, string $amount, TransactionSubTypeEnum $subtype, string $description): void
    {
        $exchangeWallet = $this->lockedExchangeUsdtWallet();
        $balanceBefore  = $exchangeWallet->balance;
        $exchangeWallet->increment('balance', $amount);

        Transaction::create([
            'user_id'              => (int) config('bitexroom.user_id', 1),
            'wallet_id'            => $exchangeWallet->id,
            'bot_order_id'         => $execution->bot_order_id,
            'bot_buy_execution_id' => $execution->id,
            'amount'               => $amount,
            'balance'              => $balanceBefore,
            'coin_price'           => '1',
            'type'                 => TransactionTypeEnum::BOT,
            'subtype'              => $subtype,
            'status'               => TransactionStatusEnum::SUCCESS,
            'description'          => $description,
        ]);
    }

    private function lockedExchangeUsdtWallet(): Wallet
    {
        return Wallet::where('user_id', (int) config('bitexroom.user_id', 1))
            ->where('currency_symbol', 'USDT')
            ->lockForUpdate()
            ->firstOrFail();
    }
}
