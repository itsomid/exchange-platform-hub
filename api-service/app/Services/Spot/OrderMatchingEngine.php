<?php

namespace App\Services\Spot;

use App\Enums\RefExchangeSellStatusEnum;
use App\Enums\SpotOrderSideEnum;
use App\Enums\SpotOrderStatusEnum;
use App\Enums\SpotOrderTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Events\UserNotification;
use App\Jobs\BroadcastOrderBook;
use App\Jobs\BuyOnRefExchangeForSpotTrade;
use App\Jobs\SellOnRefExchangeForSpotTrade;
use App\Helpers\Math;
use App\Models\LockedBalanceDetail;
use App\Enums\SpotOrderSourceEnum;
use App\Models\Market;
use App\Models\Setting;
use App\Models\SpotOrder;
use App\Models\SpotTrade;
use App\Models\TradingCommission;
use App\Repositories\DTO\Transaction\CreateTransactionRequestDTO;
use App\Repositories\Interfaces\TransactionRepositoryInterface;
use App\Repositories\Interfaces\WalletRepositoryInterface;
use App\Services\SpotBot\InMemoryOrderBookService;
use App\Services\SpotBot\InMemoryOrderPersistenceService;
use App\Services\SpotBot\DTO\InMemoryBotOrderDTO;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

readonly class OrderMatchingEngine
{
    public function __construct(
        private WalletRepositoryInterface               $walletRepository,
        private readonly TransactionRepositoryInterface $transactionRepository,
        private readonly InMemoryOrderBookService       $inMemoryOrderBook,
        private readonly InMemoryOrderPersistenceService $persistenceService,
    ) {}

    public function processOrder(): void
    {
        $orders = SpotOrder::query()
            ->where('status', SpotOrderStatusEnum::OPEN)
            ->get();

        foreach ($orders as $order) {
            // Maybe this order matched with another order
            $order->refresh();
            DB::beginTransaction();
            try {
                if ($order->type === SpotOrderTypeEnum::MARKET) {
                    $this->market($order);
                } elseif ($order->type === SpotOrderTypeEnum::LIMIT) {
                    $this->limit($order);
                }
                DB::commit();
            } catch (Throwable $e) {
                DB::rollBack();
                //Log::channel('spot-order-matching')->error('Order matching failed: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
    }

    /**
     * Entry point for matching one order (user API and spot bot).
     *
     * Matching for a market runs one caller at a time, inside a DB transaction, on a
     * freshly locked copy of the order. So a caller never fills an order from a stale
     * filled_quantity, never re-processes an order another caller already closed, and
     * a failure part way through leaves no half-written trade behind.
     */
    public function match(SpotOrder $order): void
    {
        Cache::lock("spot-match:{$order->market_id}", 30)->block(10, function () use ($order) {
            DB::transaction(function () use ($order) {
                $order = SpotOrder::query()->lockForUpdate()->find($order->id);
                if ($order === null || $order->status !== SpotOrderStatusEnum::OPEN) {
                    return;
                }

                $order->type === SpotOrderTypeEnum::MARKET ? $this->market($order) : $this->limit($order);
            });
        });
    }

    public function market(SpotOrder $order): void
    {
        $oppositeType = $order->side === SpotOrderSideEnum::BUY ? SpotOrderSideEnum::SELL : SpotOrderSideEnum::BUY;
        $sortType = $order->side === SpotOrderSideEnum::BUY ? 'ASC' : 'DESC';

        // Store initial amount needed to detect partial fills later
        $initialRemindedQuantity = $order->getRemindedQuantity();
        if (Math::comp($initialRemindedQuantity, 0) <= 0) {
            return; // Already filled somehow before processing
        }

        // Get opposite orders from both database and Redis (bot orders)
        $oppositeOrdersData = $this->getOppositeOrders($order, $oppositeType, $sortType);

        foreach ($oppositeOrdersData as $oppositeOrderData) {
            // Double check reminded quantity within the loop
            if ($order->getRemindedQuantity() <= 0) { // Fresh value via model updates
                break;
            }

            // Convert to SpotOrder model (if bot order, will be persisted to DB)
            $oppositeOrder = $this->ensureSpotOrderModel($oppositeOrderData);

            // Price is determined by the matched limit order (maker)
            // No need to set $order->price here, completeOrder uses $makerOrder->price

            // Safety guard: for market BUY orders, verify the buyer has sufficient available
            // balance at the maker's actual price before executing the trade. The pre-order
            // validation uses the best ask, but fills can span multiple price levels, so
            // each fill must be checked individually to prevent negative balances.
            if ($order->side === SpotOrderSideEnum::BUY && $oppositeOrder->price !== null) {
                $proposedTradeQty = Math::comp($order->getRemindedQuantity(), $oppositeOrder->getRemindedQuantity()) <= 0
                    ? $order->getRemindedQuantity()
                    : $oppositeOrder->getRemindedQuantity();
                $requiredCost = Math::mul($proposedTradeQty, $oppositeOrder->price);
                $buyerWallet = $this->walletRepository->getOneOrCreateByCurrencyWithLock(
                    $order->market->quote_currency,
                    $order->user_id
                );
                if (Math::comp($buyerWallet->available_balance, $requiredCost) === -1) {
                    // Log::channel('spot-order-matching')->warning(
                    //     "Market BUY order {$order->id}: insufficient balance "
                    //     . "({$buyerWallet->available_balance} {$order->market->quote_currency}) "
                    //     . "for required trade cost {$requiredCost} at price {$oppositeOrder->price}. "
                    //     . 'Cancelling remaining order.'
                    // );
                    $this->cancelRemainingMarketOrder($order);
                    break;
                }
            }

            $this->completeOrder($order, $oppositeOrder);
            $this->broadcastOrderBook($order->market_id);
        }

        // ---- Start: Added Logic for Partial/No Fill ----
        $order->refresh(); // Get the latest state after potential updates in completeOrder

        $finalRemindedQuantity = $order->getRemindedQuantity();

        // Check if the order is still open and has remaining quantity
        if ($order->status === SpotOrderStatusEnum::OPEN && Math::comp($finalRemindedQuantity, 0) === 1) {
            if (Math::comp($finalRemindedQuantity, $initialRemindedQuantity) === 0) {
                // Case 1: No fills occurred at all
               // Log::channel('spot-order-matching')->info("Market order {$order->id} could not be filled. Canceling.");
                $this->cancelRemainingMarketOrder($order);
            } elseif (Math::comp($finalRemindedQuantity, $initialRemindedQuantity) === -1) {
                // Case 2: Partially filled
                //Log::channel('spot-order-matching')->info("Market order {$order->id} was partially filled. Canceling remaining quantity: {$finalRemindedQuantity}.");
                $this->cancelRemainingMarketOrder($order);
            }
            // If $finalRemindedQuantity is somehow greater than initial, it's an error state.
            // If $finalRemindedQuantity is zero or less, it was fully filled, do nothing here.
        }
        // ---- End: Added Logic for Partial/No Fill ----
    }

    public function limit(SpotOrder $order): void
    {
        $oppositeType = $order->side === SpotOrderSideEnum::BUY ? SpotOrderSideEnum::SELL : SpotOrderSideEnum::BUY;
        $sortType = $order->side === SpotOrderSideEnum::BUY ? 'ASC' : 'DESC';

        // -------------------------------------------------------------
        // Price Deviation Protection for LIMIT orders
        // Goal: Allow user to place any price but prevent an extremely
        //       outlier price (far beyond current best opposite price)
        //       from immediately matching against the book.
        //       Instead, such an order should be posted untouched.
        // Config: setting key 'spot_limit_max_deviation_percent'
        //   - If not set or zero/negative -> feature disabled (legacy behavior)
        //   - For BUY: if order.price > bestAsk * (1 + deviation%) skip matching
        //   - For SELL: if order.price < bestBid * (1 - deviation%) skip matching
        // -------------------------------------------------------------

        // Read from config with default 10%
        $maxDeviationPercent = (float) config('spot.spot_limit_max_deviation_percent', 10);

        if ($maxDeviationPercent > 0 && $order->price !== null) {
            // Fetch best opposite price from DB (existing open orders)
            $dbBestOpposite = SpotOrder::query()
                ->where('side', $oppositeType)
                ->where('market_id', $order->market_id)
                ->where('status', SpotOrderStatusEnum::OPEN)
                ->where('user_id', '!=', $order->user_id)
                ->whereNotNull('price')
                ->orderBy('price', $order->side === SpotOrderSideEnum::BUY ? 'asc' : 'desc')
                ->value('price');

            // Fetch best opposite price from in-memory (bot) orders
            $inMemoryOpposites = $this->inMemoryOrderBook->getMarketOrders($order->market_id, $oppositeType, 100);
            $inMemoryBestOpposite = null;
            foreach ($inMemoryOpposites as $memOrder) {
                if ($memOrder->price === null) {
                    continue; // skip market bot orders for deviation calc
                }
                if ($inMemoryBestOpposite === null) {
                    $inMemoryBestOpposite = $memOrder->price;
                } else {
                    $comp = Math::comp($memOrder->price, $inMemoryBestOpposite);
                    // For BUY we want lowest ask, for SELL we want highest bid
                    if ($order->side === SpotOrderSideEnum::BUY) {
                        if ($comp === -1) { // mem price < current best
                            $inMemoryBestOpposite = $memOrder->price;
                        }
                    } else { // SELL -> choose highest bid
                        if ($comp === 1) { // mem price > current best
                            $inMemoryBestOpposite = $memOrder->price;
                        }
                    }
                }
            }

            // Determine final best opposite price considering both sources
            $bestOppositePrice = $dbBestOpposite;
            if ($inMemoryBestOpposite !== null) {
                if ($bestOppositePrice === null) {
                    $bestOppositePrice = $inMemoryBestOpposite;
                } else {
                    $comp = Math::comp($inMemoryBestOpposite, $bestOppositePrice);
                    if ($order->side === SpotOrderSideEnum::BUY) {
                        if ($comp === -1) { // in-memory ask lower
                            $bestOppositePrice = $inMemoryBestOpposite;
                        }
                    } else { // SELL
                        if ($comp === 1) { // in-memory bid higher
                            $bestOppositePrice = $inMemoryBestOpposite;
                        }
                    }
                }
            }

            if ($bestOppositePrice !== null) {
                // Calculate deviation percent
                if ($order->side === SpotOrderSideEnum::BUY) {
                    // Order price above best ask
                    $priceDiff = Math::sub($order->price, $bestOppositePrice);
                    if (Math::comp($priceDiff, 0) === 1) {
                        $deviationPercent = Math::mul(Math::div($priceDiff, $bestOppositePrice), 100);
                        if (Math::comp($deviationPercent, $maxDeviationPercent) === 1) {
                           // Log::channel('spot-order-matching')->info('[LIMIT-PROTECTION] Skipping immediate match for BUY order '.$order->id.' price='.$order->price.' bestAsk='.$bestOppositePrice.' deviation='.$deviationPercent.'% > '.$maxDeviationPercent.'%');
                            return; // Post order without matching
                        }
                    }
                } else { // SELL
                    // Order price below best bid
                    $priceDiff = Math::sub($bestOppositePrice, $order->price);
                    if (Math::comp($priceDiff, 0) === 1) {
                        $deviationPercent = Math::mul(Math::div($priceDiff, $bestOppositePrice), 100);
                        if (Math::comp($deviationPercent, $maxDeviationPercent) === 1) {
                           // Log::channel('spot-order-matching')->info('[LIMIT-PROTECTION] Skipping immediate match for SELL order '.$order->id.' price='.$order->price.' bestBid='.$bestOppositePrice.' deviation='.$deviationPercent.'% > '.$maxDeviationPercent.'%');
                            return; // Post order without matching
                        }
                    }
                }
            }
        }

        // Get opposite orders from both database and Redis (bot orders)
        $oppositeOrdersData = $this->getOppositeOrdersForLimit($order, $oppositeType, $sortType);

        foreach ($oppositeOrdersData as $oppositeOrderData) {
            if ($order->getRemindedQuantity() <= 0) {
                break;
            }

            // Convert to SpotOrder model (if bot order, will be persisted to DB)
            $oppositeOrder = $this->ensureSpotOrderModel($oppositeOrderData);

            $this->completeOrder($order, $oppositeOrder);
            $this->broadcastOrderBook($order->market_id);
            if ($order->status === SpotOrderStatusEnum::COMPLETED) {
                $this->broadcastUserNotifications($order->user_id);
            }
            if ($oppositeOrder->status === SpotOrderStatusEnum::COMPLETED) {
                $this->broadcastUserNotifications($oppositeOrder->user_id);
            }
        }
    }

    private function completeOrder(SpotOrder $order, SpotOrder $oppositeOrder): void
    {
        $spotMakerFee = Setting::getSetting('spot_maker_fee');
        $spotTakerFee = Setting::getSetting('spot_taker_fee');
        $tradeQuantity = Math::comp($order->getRemindedQuantity(), $oppositeOrder->getRemindedQuantity()) <= 0
            ? $order->getRemindedQuantity()
            : $oppositeOrder->getRemindedQuantity();

        $order->update(['filled_quantity' => Math::add($order->filled_quantity, $tradeQuantity)]);
        $oppositeOrder->update(['filled_quantity' => Math::add($oppositeOrder->filled_quantity, $tradeQuantity)]);

        // **Detect Maker & Taker**
        // The order that was in the book first is the maker. $order is usually the incoming
        // one, but the spot bot re-matches resting user orders against its newer orders.
        $orderWasResting = $order->type === SpotOrderTypeEnum::LIMIT
            && $order->created_at->lt($oppositeOrder->created_at);
        $takerOrder = $orderWasResting ? $oppositeOrder : $order;
        $makerOrder = $orderWasResting ? $order : $oppositeOrder;

        $spotTrade = SpotTrade::query()
            ->create([
                'maker_order_id' => $makerOrder->id,
                'taker_order_id' => $takerOrder->id,
                'quantity' => $tradeQuantity,
                'price' => $makerOrder->price,
                'market_id' => $order->market_id,
            ]);

        // Calculate trade cost (in quote currency)
        $tradeCost = Math::mul($tradeQuantity, $makerOrder->price);

        // Calculate commission based on what each party receives
        // If maker is buying, they receive base currency, otherwise quote currency

        if ($makerOrder->side === SpotOrderSideEnum::BUY) {
            // Maker buys and receives base currency (e.g., TRX)
            $makerCommissionAmount = $this->calcCommission($tradeQuantity, Math::div($spotMakerFee, 100));
            $makerCommissionCurrency = $order->market->base_currency;
        } else {
            // Maker sells and receives quote currency (e.g., USDT)
            $makerCommissionAmount = $this->calcCommission($tradeCost, Math::div($spotMakerFee, 100));
            $makerCommissionCurrency = $order->market->quote_currency;
        }

        // If taker is buying, they receive base currency, otherwise quote currency
        if ($takerOrder->side === SpotOrderSideEnum::BUY) {
            // Taker buys and receives base currency (e.g., TRX)
            $takerCommissionAmount = $this->calcCommission($tradeQuantity, Math::div($spotTakerFee, 100));
            $takerCommissionCurrency = $order->market->base_currency;
        } else {
            // Taker sells and receives quote currency (e.g., USDT)
            $takerCommissionAmount = $this->calcCommission($tradeCost, Math::div($spotTakerFee, 100));
            $takerCommissionCurrency = $order->market->quote_currency;
        }

        TradingCommission::query()
            ->create([
                'spot_trade_id' => $spotTrade->id,
                'maker_commission_amount' => $makerCommissionAmount,
                'maker_commission_percentage' => $spotMakerFee,
                'maker_commission_currency' => $makerCommissionCurrency,
                'taker_commission_amount' => $takerCommissionAmount,
                'taker_commission_percentage' => $spotTakerFee,
                'taker_commission_currency' => $takerCommissionCurrency,
            ]);


        $this->addTransactions($order, $spotTrade, $makerCommissionAmount, $takerCommissionAmount);
        $this->addTransactions($oppositeOrder, $spotTrade, $makerCommissionAmount, $takerCommissionAmount);

        $this->updateWallets($takerOrder, $makerOrder, $tradeQuantity, $makerOrder->price, $makerCommissionAmount, $takerCommissionAmount);

        
        // Hedge on the reference exchange when one side of the trade is the bot.
        $this->dispatchRefExchangeHedgeIfBot($takerOrder, $makerOrder, $spotTrade, $tradeQuantity);

        if ($order->getRemindedQuantity() <= 0) {
            // $order->price = $order->getOriginal('price'); // REMOVE THIS for market orders
            if ($order->type !== SpotOrderTypeEnum::MARKET) { // Only reset price for limit orders
                $order->price = $order->getOriginal('price');
            }
            $order->update(['status' => SpotOrderStatusEnum::COMPLETED]);

            // Update description before deleting locked balance for completed order
            $lockedDetail = LockedBalanceDetail::query()->where('spot_order_id', $order->id)->first();
            if ($lockedDetail) {
                $description = "تکمیل سفارش اسپات #{$order->id} - پر شده: {$order->filled_quantity}";
                $lockedDetail->update(['description' => $description]);
            }

            LockedBalanceDetail::query()
                ->where('spot_order_id', $order->id)
                ->delete();
            // Broadcast user notification for the completed order
            $this->broadcastUserNotifications($order->user_id);

            // --- شروع منطق جدید برای سفارش مارکت ---
            if ($order->type === SpotOrderTypeEnum::MARKET) {
                // محاسبه میانگین قیمت تمام معاملات انجام‌شده برای این سفارش
                $avgPrice = \App\Models\SpotTrade::query()
                    ->where('taker_order_id', $order->id)
                    ->avg('price');
                if ($avgPrice !== null) {
                    $order->update(['price' => $avgPrice]);
                }
            }
            // --- پایان منطق جدید ---
        }

        if ($oppositeOrder->getRemindedQuantity() <= 0) {
            // $oppositeOrder->price = $oppositeOrder->getOriginal('price'); // REMOVE THIS if opposite is market
            if ($oppositeOrder->type !== SpotOrderTypeEnum::MARKET) { // Only reset price for limit orders
                $oppositeOrder->price = $oppositeOrder->getOriginal('price');
            }
            $oppositeOrder->update(['status' => SpotOrderStatusEnum::COMPLETED]);

            // Update description before deleting locked balance for completed opposite order
            $oppositeLockedDetail = LockedBalanceDetail::query()->where('spot_order_id', $oppositeOrder->id)->first();
            if ($oppositeLockedDetail) {
                $description = "تکمیل سفارش اسپات #{$oppositeOrder->id} - پر شده: {$oppositeOrder->filled_quantity}";
                $oppositeLockedDetail->update(['description' => $description]);
            }

            LockedBalanceDetail::query()
                ->where('spot_order_id', $oppositeOrder->id)
                ->delete();
            // Broadcast user notification for the completed opposite order
            $this->broadcastUserNotifications($oppositeOrder->user_id);
        }
    }

    private function addTransactions(SpotOrder $spotOrder, SpotTrade $spotTrade, string $makerCommissionAmount, string $takerCommissionAmount): void
    {
        // ارزهای مارکت را مستقیم از market بگیر (نباید بر اساس side تغییر کنند)
        $baseCurrency = $spotOrder->market->base_currency;   // مثلا ETH
        $quoteCurrency = $spotOrder->market->quote_currency; // مثلا USDT

        $walletBaseCurrency = $this->walletRepository->getOrCreateWallet($spotOrder->user_id, $baseCurrency);
        $walletQuoteCurrency = $this->walletRepository->getOrCreateWallet($spotOrder->user_id, $quoteCurrency);

        // تعیین چه چیزی دریافت و چه چیزی پرداخت میشه
        if ($spotOrder->side === SpotOrderSideEnum::BUY) {
            // خرید: دریافت base (ETH)، پرداخت quote (USDT)
            $receiveAmount = $spotTrade->quantity; // ETH
            $payAmount = Math::mul($spotTrade->quantity, $spotTrade->price); // USDT
            $receiveWallet = $walletBaseCurrency;
            $payWallet = $walletQuoteCurrency;
        } else {
            // فروش: دریافت quote (USDT)، پرداخت base (ETH)
            $receiveAmount = Math::mul($spotTrade->quantity, $spotTrade->price); // USDT
            $payAmount = $spotTrade->quantity; // ETH
            $receiveWallet = $walletQuoteCurrency;
            $payWallet = $walletBaseCurrency;
        }

        // Capture موجودی‌های اولیه قبل از هر تراکنش
        $initialReceiveBalance = $receiveWallet->balance;
        $initialPayBalance = $payWallet->balance;

        // تراکنش دریافت (BUY) - با موجودی اولیه
        $this->transactionRepository->create(
            resolve(CreateTransactionRequestDTO::class)
                ->setSpotTradeId($spotTrade->id)
                ->setUserId($spotOrder->user_id)
                ->setType(TransactionTypeEnum::BUY)
                ->setAmount($receiveAmount)
                ->setCoinPrice($spotOrder->side === SpotOrderSideEnum::BUY ? $spotTrade->price : "1")
                ->setStatus(TransactionStatusEnum::SUCCESS)
                ->setBalance($initialReceiveBalance)
                ->setDescription(
                    sprintf(
                        '%s %s %s',
                        $spotOrder->side === SpotOrderSideEnum::BUY ? 'خرید' : 'فروش',
                        formatNumberTrimZeros((float)$spotTrade->quantity),
                        $spotOrder->market->base_currency
                    )
                )
                ->setSubtype(TransactionSubTypeEnum::SPOT)
                ->setWalletId($receiveWallet->id)
        );

        // محاسبه موجودی بعد از دریافت
        $balanceAfterReceive = Math::add($initialReceiveBalance, $receiveAmount);

        // تراکنش پرداخت (SELL) - با موجودی اولیه
        $this->transactionRepository->create(
            resolve(CreateTransactionRequestDTO::class)
                ->setSpotTradeId($spotTrade->id)
                ->setUserId($spotOrder->user_id)
                ->setType(TransactionTypeEnum::SELL)
                ->setAmount(Math::mul($payAmount, '-1'))
                ->setCoinPrice($spotOrder->side === SpotOrderSideEnum::BUY ? "1" : $spotTrade->price)
                ->setStatus(TransactionStatusEnum::SUCCESS)
                ->setBalance($initialPayBalance)
                ->setDescription(
                    sprintf(
                        '%s %s %s',
                        $spotOrder->side === SpotOrderSideEnum::BUY ? 'خرید' : 'فروش',
                        formatNumberTrimZeros((float)$spotTrade->quantity),
                        $spotOrder->market->base_currency
                    )
                )
                ->setSubtype(TransactionSubTypeEnum::SPOT)
                ->setWalletId($payWallet->id)
        );

        // Determine which commission applies based on the order's role in this trade
        if ($spotTrade->maker_order_id === $spotOrder->id) {
            $commissionAmount = $makerCommissionAmount;
        } else {
            $commissionAmount = $takerCommissionAmount;
        }

        // کارمزد از ارزی که دریافت میشه کسر میشه
        // برای BUY: از ETH کسر میشه
        // برای SELL: از USDT کسر میشه
        $commissionWallet = $receiveWallet;
        $commissionBalanceBeforeFee = $balanceAfterReceive; // موجودی بعد از دریافت، قبل از کسر کارمزد

        // تراکنش Commission - با موجودی بعد از تراکنش‌های دریافت/پرداخت
        $this->transactionRepository->create(
            resolve(CreateTransactionRequestDTO::class)
                ->setSpotTradeId($spotTrade->id)
                ->setUserId($spotOrder->user_id)
                ->setType(TransactionTypeEnum::FEE)
                ->setAmount(Math::mul($commissionAmount, '-1'))
                ->setCoinPrice($spotOrder->side === SpotOrderSideEnum::BUY ? $spotTrade->price : "1")
                ->setStatus(TransactionStatusEnum::SUCCESS)
                ->setBalance($commissionBalanceBeforeFee)
                ->setDescription(
                    sprintf(
                        'کارمزد معامله اسپات %s %s به ارزش %s',
                        $spotOrder->side === SpotOrderSideEnum::BUY ? 'خرید' : 'فروش',
                        $spotOrder->market->base_currency,
                        formatNumberTrimZeros((float)$commissionAmount),
                    )
                )
                ->setSubtype(TransactionSubTypeEnum::SPOT)
                ->setWalletId($commissionWallet->id)
        );
    }

    public function calcCommission($tradeAmount, $fee = 0.001): string
    {
        return Math::mul($tradeAmount, $fee);
    }

    private function updateWallets(SpotOrder $takerOrder, SpotOrder $makerOrder, $tradeQuantity, $tradePrice, $makerCommission, $takerCommission): void
    {
        $baseCurrency = $takerOrder->market->base_currency; // Example: BTC
        $quoteCurrency = $takerOrder->market->quote_currency; // Example: USDT

        $actualTradeCost = Math::mul($tradeQuantity, $tradePrice);
        // $expectedTradeCost = Math::mul($tradeQuantity, $takerOrder->price); // <-- Line 361: Error occurs here if $takerOrder->price is null

        // **Taker Updates**
        if ($takerOrder->side === SpotOrderSideEnum::BUY) {
            // Buyer (Taker) receives base currency, pays in quote currency
            // Commission is taken from base currency (what they receive)

            $takerReceiveQty = Math::sub($tradeQuantity, $takerCommission);

            if ($takerOrder->type !== SpotOrderTypeEnum::MARKET && $takerOrder->source !== SpotOrderSourceEnum::BOT) {
                // Expected cost based on taker limit price for this executed quantity
                $expectedTradeCost = ($takerOrder->price !== null)
                    ? Math::mul($tradeQuantity, $takerOrder->price)
                    : $actualTradeCost;

                // Reduce wallet locked balance by the expected cost (release full lock for this fill)
                $this->releaseBuyLock($takerOrder, $quoteCurrency, $expectedTradeCost);
            }

            $this->walletRepository->increaseBalance($takerOrder->user_id, $baseCurrency, $takerReceiveQty);

            //Decrease Quote Currency
            $this->walletRepository->decreaseBalance($takerOrder->user_id, $quoteCurrency, $actualTradeCost);

            // Refund logic removed: we already released the full expected lock for this fill above.
        } else {
            // Seller (Taker) receives quote currency, pays in base currency
            // Commission is taken from quote currency (what they receive)
            $takerReceiveQuote = Math::sub($actualTradeCost, $takerCommission);

            if ($takerOrder->type !== SpotOrderTypeEnum::MARKET && $takerOrder->source !== SpotOrderSourceEnum::BOT) {
                $this->walletRepository->decreaseLockedBalance($takerOrder->user_id, $baseCurrency, $tradeQuantity);

                // Update LockedBalanceDetail for SELL orders during partial matches
                $lockedDetail = LockedBalanceDetail::query()->where('spot_order_id', $takerOrder->id)->first();
                if ($lockedDetail) {
                    $lockedDetail->amount = Math::sub($lockedDetail->amount, $tradeQuantity);
                    $lockedDetail->save();
                }
            }


            $this->walletRepository->increaseBalance($takerOrder->user_id, $quoteCurrency, $takerReceiveQuote);

            //Decrease Base Currency balance (what they sold)
            $this->walletRepository->decreaseBalance($takerOrder->user_id, $baseCurrency, $tradeQuantity);
        }

        // **Maker Updates**
        if ($makerOrder->side === SpotOrderSideEnum::BUY) {
            // Buyer (Maker) receives base currency, pays in quote currency
            // Commission is taken from base currency (what they receive)
            $makerReceiveQty = Math::sub($tradeQuantity, $makerCommission);

            //increase Receive Coin Balance
            $this->walletRepository->increaseBalance($makerOrder->user_id, $baseCurrency, $makerReceiveQty);

            //Decrease Quote Currency
            $this->walletRepository->decreaseBalance($makerOrder->user_id, $quoteCurrency, $actualTradeCost);

            if ($makerOrder->source !== SpotOrderSourceEnum::BOT) {
                $this->releaseBuyLock($makerOrder, $quoteCurrency, $actualTradeCost);
            }
        } else {
            // Seller (Maker) receives quote currency, pays in base currency
            // Commission is taken from quote currency (what they receive)
            $makerReceiveQuote = Math::sub($actualTradeCost, $makerCommission);
            $this->walletRepository->increaseBalance($makerOrder->user_id, $quoteCurrency, $makerReceiveQuote);

            if ($makerOrder->source !== SpotOrderSourceEnum::BOT) {
                $this->walletRepository->decreaseLockedBalance($makerOrder->user_id, $baseCurrency, $tradeQuantity);
            }

            // Update LockedBalanceDetail for SELL Maker orders during partial matches
            $lockedDetail = LockedBalanceDetail::query()->where('spot_order_id', $makerOrder->id)->first();
            if ($lockedDetail) {
                $lockedDetail->amount = Math::sub($lockedDetail->amount, $tradeQuantity);
                $lockedDetail->save();
            }

            //Decrease Quote Currency
            $this->walletRepository->decreaseBalance($makerOrder->user_id, $baseCurrency, $tradeQuantity);
        }
    }

    /**
     * Release the quote currency a BUY order locked for this fill, on the wallet and on its
     * LockedBalanceDetail alike. Each fill is cut to the 8 decimals a lock is stored with,
     * so the last fill releases whatever is left instead of its own cost.
     */
    private function releaseBuyLock(SpotOrder $order, string $quoteCurrency, string $cost): void
    {
        $lockedDetail = LockedBalanceDetail::query()->where('spot_order_id', $order->id)->first();

        $amount = $lockedDetail && Math::comp($order->getRemindedQuantity(), 0) <= 0
            ? $lockedDetail->amount
            : bcadd($cost, '0', 8);

        $this->walletRepository->decreaseLockedBalance($order->user_id, $quoteCurrency, $amount);

        if ($lockedDetail) {
            $lockedDetail->amount = Math::sub($lockedDetail->amount, $amount);
            $lockedDetail->save();
        }
    }

    private function broadcastOrderBook(int $marketId): void
    {
        // Funnel all broadcasts through the unique job to throttle & deduplicate
        BroadcastOrderBook::dispatch($marketId);
    }

    private function broadcastUserNotifications(int $userId): void
    {
        UserNotification::dispatch($userId, __('user_notifications.spot_order.order_completed', locale: 'fa'));
    }

    /**
     * Cancels the remaining part of an open market order.
     */
    private function cancelRemainingMarketOrder(SpotOrder $order): void
    {
        // Ensure it's still a market order and open before proceeding
        if ($order->type === SpotOrderTypeEnum::MARKET && $order->status === SpotOrderStatusEnum::OPEN) {
            DB::transaction(function () use ($order) {
                // Determine the correct cancellation status
                $initialQuantity = $order->getOriginal('quantity'); // Or however you store the initial total quantity
                $filledQuantity = $order->filled_quantity;
                $newStatus = SpotOrderStatusEnum::CANCELED; // Default to canceled

                // Check if any part of the order was filled before cancellation
                if (Math::comp($filledQuantity, 0) === 1 && Math::comp($filledQuantity, $initialQuantity) === -1) {
                    $newStatus = SpotOrderStatusEnum::PARTIALLY_FILLED_CANCELED;
                    //Log::channel('spot-order-matching')->info("Market order {$order->id} was partially filled. Setting status to PARTIALLY_FILLED_CANCELED.");
                } else {
                    //Log::channel('spot-order-matching')->info("Market order {$order->id} had no fills before cancellation. Setting status to CANCELED.");
                }   

                $order->status = $newStatus; // Use the determined status
                $order->save();

                // Release remaining locked balance for non-bot orders only
                if ($order->source !== SpotOrderSourceEnum::BOT) {
                    $this->releaseRemainingLockedBalance($order);
                }

                // Update description before deleting locked balance for canceled market order (skip for bots)
                if ($order->source !== SpotOrderSourceEnum::BOT) {
                    $lockedDetail = LockedBalanceDetail::query()->where('spot_order_id', $order->id)->first();
                    if ($lockedDetail) {
                        $description = '';
                        if (Math::comp($filledQuantity, 0) !== 0) {
                            $description = "لغو سفارش مارکت #{$order->id} - پر شده: {$filledQuantity} از {$initialQuantity}";
                        } else {
                            $description = "لغو سفارش مارکت #{$order->id} - بدون پر شدن";
                        }
                        $lockedDetail->update(['description' => $description]);
                    }
                }

                // Clean up any potentially remaining locked balance detail entry (skip for bots)
                if ($order->source !== SpotOrderSourceEnum::BOT) {
                    LockedBalanceDetail::query()
                        ->where('spot_order_id', $order->id)
                        ->delete();
                }

                // Optionally notify the user about the cancellation
                // UserNotification::dispatch($order->user_id, __('user_notifications.spot_order.market_order_canceled', ['status' => $newStatus->value], locale: 'fa'));

            });
            // Update the order book after cancellation
            $this->broadcastOrderBook($order->market_id);
        } else {
            //Log::channel('spot-order-matching')->warning("Attempted to cancel order {$order->id} which is not an open market order. Status: {$order->status->value}, Type: {$order->type->value}");
        }
    }

    /**
     * Releases the locked balance for the canceled portion of a market order.
     */
    private function releaseRemainingLockedBalance(SpotOrder $order): void
    {
        // Use refresh to ensure we have the latest quantity info
        $order->refresh();
        // Calculate remaining quantity based on initial and filled, NOT getRemindedQuantity() as status is changing
        $initialQuantity = $order->getOriginal('quantity');
        $filledQuantity = $order->filled_quantity;
        $remainedQuantity = Math::sub($initialQuantity, $filledQuantity);


        if (Math::comp($remainedQuantity, 0) <= 0) {
            //Log::channel('spot-order-matching')->info("No remaining quantity ({$remainedQuantity}) to release balance for order {$order->id}. Initial: {$initialQuantity}, Filled: {$filledQuantity}");
            return; // Nothing to release
        }

        //Log::channel('spot-order-matching')->info("Attempting to release balance for remaining quantity {$remainedQuantity} of order {$order->id}.");


        try {
            if ($order->side === SpotOrderSideEnum::BUY) {
                // Market Buy: Locked quote currency.
                // We need to know how much quote currency is *still* locked for the remaining UNFILLED quantity.
                // This is tricky without knowing the average fill price or the exact lock amount remaining.
                // Assuming LockedBalanceDetail holds the *total initial lock* or is updated precisely.
                // SAFER APPROACH: Recalculate the required lock for the *filled* amount and unlock the difference.

                // Let's assume LockedBalanceDetail holds the *current remaining* lock amount.
                // This requires LockedBalanceDetail to be updated during partial fills, which is complex.
                // If LockedBalanceDetail only holds the initial lock, this logic is incorrect.

                $lockedDetail = LockedBalanceDetail::query()->where('spot_order_id', $order->id)->first();
                if ($lockedDetail && Math::comp($lockedDetail->amount, 0) === 1) {
                    // WARNING: This assumes $lockedDetail->amount is the *remaining* lock, not the initial lock.
                    $amountToUnlock = $lockedDetail->amount;
                    // Decrease locked balance (which should increase available balance)
                    $this->walletRepository->decreaseLockedBalance($order->user_id, $order->market->quote_currency, $amountToUnlock);
                    //Log::channel('spot-order-matching')->info("Released remaining locked quote balance for canceled market buy order {$order->id} based on LockedBalanceDetail. Amount: {$amountToUnlock}");
                } else {
                    // Fallback/Warning: If LockedBalanceDetail is missing or zero, or holds initial lock.
                    //Log::channel('spot-order-matching')->error("Could not find valid/updated LockedBalanceDetail to release funds accurately for canceled market buy order {$order->id}. Remained quantity: {$remainedQuantity}. Manual check required or revise unlock logic.");
                    // !! Consider implementing a more robust unlock calculation based on filled amount/price if possible !!
                }
            } else {
                // Market Sell: For MARKET orders, no base currency was locked at creation.
                // Avoid decreasing locked_balance to prevent negative values on partial fill + cancel.
                if ($order->type !== SpotOrderTypeEnum::MARKET) {
                    // For non-market sells that had base locked, unlock the unfilled remainder.
                    $currencyToUnlock = $order->market->base_currency;
                    $amountToUnlock = $remainedQuantity; // quantity that was not filled
                    $this->walletRepository->decreaseLockedBalance($order->user_id, $currencyToUnlock, $amountToUnlock);
                   // Log::channel('spot-order-matching')->info("Released remaining locked base balance for canceled non-market sell order {$order->id}. Amount: {$amountToUnlock}");
                } else {
                    // Nothing to unlock for market sells; balances were taken directly from available.
                   // Log::channel('spot-order-matching')->info("No locked balance to release for canceled market sell order {$order->id}. Remaining quantity: {$remainedQuantity}");
                }
            }
        } catch (Throwable $e) {
            //Log::channel('spot-order-matching')->error("Failed to release locked balance for canceled order {$order->id}: " . $e->getMessage(), ['exception' => $e]);
            // Rethrow or handle appropriately - failing to unlock funds is critical.
            throw $e;
        }
    }

    /**
     * Get opposite orders from both database and Redis, prioritized by price
     * 
     * @param SpotOrder $order
     * @param SpotOrderSideEnum $oppositeType
     * @param string $sortType 'ASC' or 'DESC'
     * @return array Array of SpotOrder objects (bot orders converted to database)
     */
    private function getOppositeOrders(SpotOrder $order, SpotOrderSideEnum $oppositeType, string $sortType): array
    {
        // Get database orders
        $dbOrders = SpotOrder::query()
            ->where('side', $oppositeType)
            ->where('market_id', $order->market_id)
            ->where('status', SpotOrderStatusEnum::OPEN)
            ->where('user_id', '!=', $order->user_id) // Prevent self-trading
            ->whereNotNull('price')
            ->lockForUpdate()
            ->get();

        // Get Redis bot orders
        $inMemoryOrders = $this->inMemoryOrderBook->getMarketOrders(
            $order->market_id,
            $oppositeType,
            100
        );

        // Convert in-memory orders to database format and combine
        $allOrders = $dbOrders->toArray();

        foreach ($inMemoryOrders as $inMemoryOrder) {
            // Convert to database format for matching
            $allOrders[] = [
                'id' => $inMemoryOrder->id,
                'user_id' => $inMemoryOrder->user_id,
                'market_id' => $inMemoryOrder->market_id,
                'side' => $inMemoryOrder->side->value,
                'price' => $inMemoryOrder->price,
                'quantity' => $inMemoryOrder->quantity,
                'filled_quantity' => $inMemoryOrder->filled_quantity,
                'status' => $inMemoryOrder->status->value,
                'type' => $inMemoryOrder->type->value,
                'is_bot_order' => true, // Flag to identify bot orders
                'in_memory_order' => $inMemoryOrder, // Keep reference
            ];
        }

        // Sort all orders by price
        usort($allOrders, function ($a, $b) use ($sortType) {
            $priceA = is_array($a) ? $a['price'] : $a->price;
            $priceB = is_array($b) ? $b['price'] : $b->price;

            $comp = Math::comp($priceA, $priceB);

            return $sortType === 'ASC' ? $comp : -$comp;
        });

        return $allOrders;
    }

    /**
     * Get opposite limit orders that cross the given limit order's price.
     *
     * An open market order is never resting liquidity: it is only filled by its own
     * market() call. Matching against it would price it at this limit's price,
     * however far from the market that is.
     *
     * @param SpotOrder $order
     * @param SpotOrderSideEnum $oppositeType
     * @param string $sortType
     * @return array
     */
    private function getOppositeOrdersForLimit(SpotOrder $order, SpotOrderSideEnum $oppositeType, string $sortType): array
    {
        $dbOrders = SpotOrder::query()
            ->where('side', $oppositeType)
            ->where('type', SpotOrderTypeEnum::LIMIT)
            ->where('market_id', $order->market_id)
            ->where('status', SpotOrderStatusEnum::OPEN)
            ->where('user_id', '!=', $order->user_id)
            ->where('price', $order->side === SpotOrderSideEnum::BUY ? '<=' : '>=', $order->price)
            ->orderBy('price', $sortType === 'ASC' ? 'asc' : 'desc')
            ->lockForUpdate()
            ->get();

        // Get Redis bot orders (only limit orders with price check)
        $inMemoryOrders = $this->inMemoryOrderBook->getMarketOrders(
            $order->market_id,
            $oppositeType,
            100
        );

        // Filter in-memory orders by price condition
        $filteredInMemoryOrders = array_filter($inMemoryOrders, function ($inMemoryOrder) use ($order) {
            if ($order->side === SpotOrderSideEnum::BUY) {
                return Math::comp($inMemoryOrder->price, $order->price) <= 0;
            } else {
                return Math::comp($inMemoryOrder->price, $order->price) >= 0;
            }
        });

        // Combine orders
        $allOrders = $dbOrders->toArray();

        foreach ($filteredInMemoryOrders as $inMemoryOrder) {
            $allOrders[] = [
                'id' => $inMemoryOrder->id,
                'user_id' => $inMemoryOrder->user_id,
                'market_id' => $inMemoryOrder->market_id,
                'side' => $inMemoryOrder->side->value,
                'price' => $inMemoryOrder->price,
                'quantity' => $inMemoryOrder->quantity,
                'filled_quantity' => $inMemoryOrder->filled_quantity,
                'status' => $inMemoryOrder->status->value,
                'type' => $inMemoryOrder->type->value,
                'is_bot_order' => true,
                'in_memory_order' => $inMemoryOrder,
            ];
        }

        // Sort by price
        usort($allOrders, function ($a, $b) use ($sortType) {
            $priceA = is_array($a) ? $a['price'] : $a->price;
            $priceB = is_array($b) ? $b['price'] : $b->price;

            $comp = Math::comp($priceA, $priceB);
            return $sortType === 'ASC' ? $comp : -$comp;
        });

        return $allOrders;
    }

    /**
     * Convert array representation to SpotOrder model
     * For bot orders, persist to database first
     * 
     * @param array|SpotOrder $orderData
     * @return SpotOrder
     */
    private function ensureSpotOrderModel($orderData): SpotOrder
    {
        if ($orderData instanceof SpotOrder) {
            return $orderData;
        }

        // Check if it's a bot order that needs to be persisted
        if (isset($orderData['is_bot_order']) && $orderData['is_bot_order'] === true) {
            $inMemoryOrder = $orderData['in_memory_order'];

            // Persist to database
            $spotOrder = $this->persistenceService->persistOrder($inMemoryOrder);

            // Delete from Redis after persisting
            $this->inMemoryOrderBook->deleteOrder($inMemoryOrder->id);

            return $spotOrder;
        }

        // If it's array but not a bot order, find existing database record
        if (isset($orderData['id'])) {
            return SpotOrder::find($orderData['id']);
        }

        throw new \Exception('Unable to convert order data to SpotOrder model');
    }

    /**
     * Hedge a bot spot trade on the reference exchange.
     *
     * Bot buys (user sold the coin) → market sell the matched quantity.
     * Bot sells (user bought the coin) → market buy the matched quantity.
     * A trade where both sides are bots keeps the existing sell hedge only.
     */
    private function dispatchRefExchangeHedgeIfBot(
        SpotOrder $takerOrder,
        SpotOrder $makerOrder,
        SpotTrade $spotTrade,
        string $tradeQuantity
    ): void {
        $market = Market::find($spotTrade->market_id);
        if (!$market || !$market->ref_exchange_sell_enabled) {
            return;
        }

        $botBuyOrder = $this->botOrderOnSide($takerOrder, $makerOrder, SpotOrderSideEnum::BUY);
        if ($botBuyOrder !== null) {
            $this->queueRefExchangeHedge($market, $spotTrade, $tradeQuantity, 'sell', $botBuyOrder);

            return;
        }

        $botSellOrder = $this->botOrderOnSide($takerOrder, $makerOrder, SpotOrderSideEnum::SELL);
        if ($botSellOrder !== null) {
            $this->queueRefExchangeHedge($market, $spotTrade, $tradeQuantity, 'buy', $botSellOrder);
        }
    }

    private function botOrderOnSide(SpotOrder $takerOrder, SpotOrder $makerOrder, SpotOrderSideEnum $side): ?SpotOrder
    {
        if ($takerOrder->source === SpotOrderSourceEnum::BOT && $takerOrder->side === $side) {
            return $takerOrder;
        }

        if ($makerOrder->source === SpotOrderSourceEnum::BOT && $makerOrder->side === $side) {
            return $makerOrder;
        }

        return null;
    }

    private function queueRefExchangeHedge(
        Market $market,
        SpotTrade $spotTrade,
        string $tradeQuantity,
        string $refSide,
        SpotOrder $botOrder
    ): void {
        $precision = $market->baseCurrency?->amount_precision ?? 8;
        $quantity = bcadd($tradeQuantity, '0', $precision);

        $minQuantity = $market->min_trade_amount ?? '0';
        if (Math::comp($quantity, '0') <= 0) {
            return;
        }

        if (Math::comp($minQuantity, '0') > 0 && Math::comp($quantity, $minQuantity) < 0) {
            Log::channel('spot-ref-exchange')->warning('Ref exchange hedge skipped: quantity below minimum', [
                'spot_trade_id' => $spotTrade->id,
                'market_id' => $spotTrade->market_id,
                'side' => $refSide,
                'quantity' => $quantity,
                'min_quantity' => $minQuantity,
            ]);

            return;
        }

        $logMessage = $refSide === 'buy'
            ? 'User buying from bot in spot trade, dispatching ref exchange buy job'
            : 'User selling to bot in spot trade, dispatching ref exchange sell job';

        Log::channel('spot-ref-exchange')->info($logMessage, [
            'spot_trade_id' => $spotTrade->id,
            'market_id' => $spotTrade->market_id,
            'quantity' => $quantity,
            'bot_order_id' => $botOrder->id,
            'bot_side' => $botOrder->side->value,
            'ref_side' => $refSide,
        ]);

        $spotTrade->update(['ref_exchange_sell_status' => RefExchangeSellStatusEnum::PENDING]);

        if ($refSide === 'buy') {
            BuyOnRefExchangeForSpotTrade::dispatch(
                $spotTrade->id,
                $spotTrade->market_id,
                $quantity
            );

            return;
        }

        SellOnRefExchangeForSpotTrade::dispatch(
            $spotTrade->id,
            $spotTrade->market_id,
            $quantity
        );
    }
}
