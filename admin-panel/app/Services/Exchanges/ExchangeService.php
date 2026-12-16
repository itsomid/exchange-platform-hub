<?php

namespace App\Services\Exchanges;

use App\Enums\RefExchangeSellStatusEnum;
use App\Enums\SpotStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Exceptions\Exchange\RefExchangeWithdrawalException;
use App\Models\Exchange;
use App\Models\ExchangeAssetsWithdrawal;
use App\Models\OTCOrder;
use App\Models\SpotTrade;
use App\Models\Transaction;
use App\Models\Wallet;
use App\Models\WalletChain;
use App\Repositories\ExchangeRepository;
use App\Repositories\Interfaces\MarketRepositoryInterface;
use App\Repositories\Interfaces\WalletRepositoryInterface;
use App\Services\Exchanges\Asset\AdminNotification;
use App\Services\Exchanges\Asset\AssetFactory;
use App\Services\Exchanges\Asset\DTO\BuyDTORequest;
use App\Services\Exchanges\Asset\DTO\BuyDTOResponse;
use App\Services\Exchanges\Asset\DTO\WithdrawRequestDTO;
use App\Services\Exchanges\Asset\Enum\WithdrawMethodEnum;
use App\Services\Exchanges\DTO\ChargeCurrencyRequestDTO;
use App\Services\Exchanges\DTO\ChargeCurrencyResponseDTO;
use App\Services\Exchanges\DTO\TriggerRefExchangeSellResponseDTO;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExchangeService
{
    public function __construct(
        private readonly MarketRepositoryInterface $marketRepository,
        private readonly ExchangeRepository $exchangeRepository,
        private readonly WalletRepositoryInterface $walletRepository,
    ) {}

    public function chargeCurrency(ChargeCurrencyRequestDTO $requestDTO): ChargeCurrencyResponseDTO
    {
        try {

            if ($requestDTO->getExchangeSlug()) {
                $exchange = $this->exchangeRepository->getExchangeBySlug($requestDTO->getExchangeSlug());
            } else {
                $exchange = $this->exchangeRepository->getActiveExchange();
            }

            $asset = AssetFactory::make($exchange->slug);

            $exchangeWallet = $this->walletRepository->getExchangeWallet($requestDTO->getCurrency());

            $chain = WalletChain::query()
                ->firstOrCreate(
                    [
                        'wallet_id' => $exchangeWallet->id,
                        'currency_chain' => $requestDTO->getCurrencyChain(),
                    ]
                );

            try {
                $response = $asset->withdraw(
                    resolve(WithdrawRequestDTO::class)
                        ->setAddress($chain->address)
                        ->setChain($requestDTO->getCurrencyChain())
                        ->setAmount($requestDTO->getQuantity())
                        ->setWithdrawMethod(WithdrawMethodEnum::ON_CHAIN)
                        ->setCurrency($exchangeWallet->currency_symbol)
                );
            } catch (Throwable $exception) {
                AdminNotification::sendRefExchangeWithdrawalFailed(
                    $exchange->name,
                    $exchangeWallet->currency_symbol,
                    (string) $requestDTO->getQuantity(),
                    $exception->getMessage()
                );

                throw $exception;
            }

            // Continue with successful withdrawal processing
            ExchangeAssetsWithdrawal::query()
                ->create([
                    'withdrawal_id' => $response->getWithdrawId(),
                    'exchange' => $exchange->slug,
                    'currency_symbol' => $exchangeWallet->currency_symbol,
                    'currency_chain' => $requestDTO->getCurrencyChain(),
                    'fee_currency' => $response->getCurrencyFee(),
                    'fee' => $response->getFee(),
                    'amount' => $response->getAmount(),
                    'actual_amount' => $response->getActualAmount(),
                    'hd_wallet_address' => $response->getAddress(),
                    'withdrawal_date' => $response->getCreatedAt(),
                    'explore_address_url' => $response->getExploreAddress(),
                ]);


            $feeCurrency = $response->getCurrencyFee();
            $baseCurrency = $exchangeWallet->currency_symbol;

            $feeCurrencyWallet = $this->walletRepository->getExchangeWallet($feeCurrency);

            $baseMarket = $this->marketRepository->getMarketBySymbol($baseCurrency, 'USDT');
            $feeMarket = $this->marketRepository->getMarketBySymbol($feeCurrency, 'USDT');



            //Base Currency
            Transaction::query()->create([
                'user_id' => config('bitexroom.user_id'),
                'wallet_id' => $exchangeWallet->id,
                'amount' => $response->getAmount(),
                'coin_price' =>  $baseMarket ? $baseMarket->activeExchangePrice->price : 1,
                'exchange_id' => $exchange->id,
                'type' => TransactionTypeEnum::REF_EXCHANGE,
                'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_WITHDRAWAL,
                'status' => TransactionStatusEnum::SUCCESS,
                'description' => sprintf(
                    'برداشت از صرافی مرجع (%s) به مقدار %s',
                    $exchange->name,
                    formatNumberTrimZeros((float) $response->getAmount())
                ),
            ]);

            // Create fee transaction if there's a fee
            if ((float)$response->getFee() > 0) {
                Transaction::query()->create([
                    'user_id' => config('bitexroom.user_id'),
                    'wallet_id' => $feeCurrencyWallet->id,
                    'amount' => -$response->getFee(),
                    'coin_price' =>  $feeMarket ? $feeMarket->activeExchangePrice->price : 0,
                    'exchange_id' => $exchange->id,
                    'type' => TransactionTypeEnum::REF_EXCHANGE,
                    'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_WITHDRAWAL_FEE,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => sprintf(
                        'استفاده %s به مقدار %s برای برداشت از صرافی مرجع (%s)',
                        $feeCurrency,
                        formatNumberTrimZeros((float) $response->getFee()),
                        $exchange->name
                    ),
                ]);
            }
        } catch (RefExchangeWithdrawalException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            $context = [
                'exchange' => isset($exchange) ? $exchange->slug : null,
                'currency' => $requestDTO->getCurrency(),
                'currency_chain' => $requestDTO->getCurrencyChain(),
                'quantity' => $requestDTO->getQuantity(),
            ];

            Log::error('Charge currency failed in ExchangeService', array_merge($context, [
                'exception_message' => $exception->getMessage(),
                'exception_code' => $exception->getCode(),
            ]));

            throw $exception;
        }

        return resolve(ChargeCurrencyResponseDTO::class)
            ->setWithdrawStatus($response->getStatus());
    }

    /**
     * Trigger a sell order in the reference exchange for an OTC order
     * that was completed without reference exchange sell
     */
    public function triggerRefExchangeSell(int $otcOrderId): TriggerRefExchangeSellResponseDTO
    {
        $otcOrder = OTCOrder::with(['market', 'exchange'])->findOrFail($otcOrderId);

        // Validate the order can be triggered
        if ($otcOrder->ref_exchange_sell_status !== RefExchangeSellStatusEnum::PENDING) {
            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('این سفارش در وضعیت مناسب برای فروش در صرافی مرجع نیست.');
        }

        $market = $otcOrder->market;
        $exchange = $this->exchangeRepository->getActiveExchange();

        if (!$exchange) {
            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('صرافی مرجع برای این سفارش یافت نشد.');
        }

        try {
            $asset = AssetFactory::make($exchange->slug);

            $response = $asset->placeOrder(
                resolve(BuyDTORequest::class)
                    ->setSide('sell')
                    ->setMarket($market->base_currency . $market->quote_currency)
                    ->setMarketType('SPOT')
                    ->setQuantity($otcOrder->quantity)
                    ->setOrderType('market')
                    ->setCurrency($market->base_currency)
            );

            if ($response->isDone()) {
                // Update OTC order status with description
                $otcOrder->update([
                    'ref_exchange_sell_status' => RefExchangeSellStatusEnum::COMPLETED,
                    'ref_exchange_description' => sprintf(
                        'فروش دستی توسط ادمین در تاریخ %s - Order ID: %s',
                        now()->format('Y-m-d H:i:s'),
                        $response->getOrderId()
                    ),
                ]);

                // Create exchange transaction record
                // Note: json_encode is used to match the double-encoded format expected by the model's accessor
                $otcOrder->refExchangeTransactions()->create([
                    'order_id' => $response->getOrderId(),
                    'exchange_id' => $exchange->id,
                    'market' => $response->getMarket(),
                    'currency_symbol' => $response->getCurrencySymbol(),
                    'amount' => $response->getAmount(),
                    'fee' => $response->getDiscountFee(),
                    'filled_amount' => $response->getFilledAmount(),
                    'side' => 'sell',
                    'response' => json_encode($response->getResponseBody()),
                ]);

                // Create wallet transactions like api-service does
                $systemUserId = config('bitexroom.user_id');
                $feeCurrency = $response->getFeeCurrency() ?? $this->getFeeCurrencyForExchange($exchange->slug);

                // Get or create wallets
                $feeWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $feeCurrency],
                    ['balance' => 0, 'available_balance' => 0]
                );
                $quoteCurrencyWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $market->quote_currency],
                    ['balance' => 0, 'available_balance' => 0]
                );
                $baseCurrencyWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $market->base_currency],
                    ['balance' => 0, 'available_balance' => 0]
                );

                // Get fee currency price
                $feeMarket = $this->marketRepository->getMarketBySymbol($feeCurrency, 'USDT');
                $feePrice = $feeMarket ? $feeMarket->activeExchangePrice->price : 0;

                // Fee transaction
                if ((float)$response->getDiscountFee() > 0) {
                    Transaction::create([
                        'user_id' => $systemUserId,
                        'wallet_id' => $feeWallet->id,
                        'otc_order_id' => $otcOrder->id,
                        'amount' => -$response->getDiscountFee(),
                        'balance' => $feeWallet->balance - $response->getDiscountFee(),
                        'coin_price' => $feeCurrency === 'USDT' ? "1" : $feePrice,
                        'exchange_id' => $exchange->id,
                        'type' => TransactionTypeEnum::REF_EXCHANGE,
                        'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_SELL_FEE,
                        'status' => TransactionStatusEnum::SUCCESS,
                        'description' => sprintf(
                            'استفاده %s به مقدار %s برای فی فروش دستی در صرافی مرجع (%s)',
                            $feeCurrency,
                            formatNumberTrimZeros((float)$response->getDiscountFee()),
                            $exchange->name
                        ),
                    ]);
                }

                // Quote currency (USDT) received transaction
                $quoteAmount = $response->getFilledValue();
                if ($feeCurrency === $market->quote_currency && (float)$response->getDiscountFee() > 0) {
                    $quoteAmount = bcsub($quoteAmount, $response->getDiscountFee(), 8);
                }

                $quoteCoinPrice = "1";
                if ($market->quote_currency !== 'USDT') {
                    $quoteMarket = $this->marketRepository->getMarketBySymbol($market->quote_currency, 'USDT');
                    $quoteCoinPrice = $quoteMarket ? $quoteMarket->activeExchangePrice->price : "0";
                }

                Transaction::create([
                    'user_id' => $systemUserId,
                    'wallet_id' => $quoteCurrencyWallet->id,
                    'otc_order_id' => $otcOrder->id,
                    'amount' => $quoteAmount,
                    'balance' => $quoteCurrencyWallet->balance + (float)$quoteAmount,
                    'coin_price' => $quoteCoinPrice,
                    'exchange_id' => $exchange->id,
                    'type' => TransactionTypeEnum::REF_EXCHANGE,
                    'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_SELL,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => sprintf(
                        'دریافت %s به مقدار %s از فروش دستی در صرافی مرجع (%s)',
                        $market->quote_currency,
                        formatNumberTrimZeros((float)$quoteAmount),
                        $exchange->name
                    ),
                ]);
                $quoteCurrencyWallet->increment('balance', (float)$quoteAmount);

                // Base currency sold transaction
                Transaction::create([
                    'user_id' => $systemUserId,
                    'wallet_id' => $baseCurrencyWallet->id,
                    'otc_order_id' => $otcOrder->id,
                    'amount' => -$response->getFilledAmount(),
                    'balance' => $baseCurrencyWallet->balance - (float)$response->getFilledAmount(),
                    'coin_price' => $market->activeExchangePrice->price ?? "0",
                    'exchange_id' => $exchange->id,
                    'type' => TransactionTypeEnum::REF_EXCHANGE,
                    'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_SELL,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => sprintf(
                        'فروش دستی %s به مقدار %s در صرافی مرجع (%s)',
                        $market->base_currency,
                        formatNumberTrimZeros((float)$response->getFilledAmount()),
                        $exchange->name
                    ),
                ]);
                $baseCurrencyWallet->decrement('balance', (float)$response->getFilledAmount());

                return resolve(TriggerRefExchangeSellResponseDTO::class)
                    ->setSuccess(true)
                    ->setMessage(sprintf(
                        'فروش %s %s در صرافی %s با موفقیت انجام شد.',
                        formatNumberTrimZeros((float)$otcOrder->quantity),
                        $market->base_currency,
                        $exchange->name
                    ));
            } else {
                $errorMessage = $this->refExchangeErrorMessage($response, $exchange);

                // Update status to failed with the error message
                $otcOrder->update([
                    'ref_exchange_sell_status' => RefExchangeSellStatusEnum::FAILED,
                    'ref_exchange_description' => $errorMessage,
                ]);

                return resolve(TriggerRefExchangeSellResponseDTO::class)
                    ->setSuccess(false)
                    ->setMessage($errorMessage);
            }
        } catch (Throwable $exception) {
            report($exception);

            $otcOrder->update([
                'ref_exchange_sell_status' => RefExchangeSellStatusEnum::FAILED,
                'ref_exchange_description' => $exception->getMessage(),
            ]);

            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('خطا در ارتباط با صرافی مرجع: ' . $exception->getMessage());
        }
    }

    /**
     * Trigger a sell order in the reference exchange for a spot trade
     * that was completed without reference exchange sell
     */
    public function triggerRefExchangeSellForSpotTrade(int $spotTradeId, ?int $adminId = null): TriggerRefExchangeSellResponseDTO
    {
        $spotTrade = SpotTrade::with(['market.activeExchangePrice.exchange'])->findOrFail($spotTradeId);

        if ($spotTrade->ref_exchange_sell_status !== RefExchangeSellStatusEnum::PENDING) {
            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('این معامله در وضعیت مناسب برای فروش در صرافی مرجع نیست.');
        }

        $market = $spotTrade->market;
        $exchange = $this->exchangeRepository->getActiveExchange();

        if (!$exchange) {
            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('صرافی مرجع برای این بازار یافت نشد.');
        }

        try {
            $asset = AssetFactory::make($exchange->slug);

            $response = $asset->placeOrder(
                resolve(BuyDTORequest::class)
                    ->setSide('sell')
                    ->setMarket($market->base_currency . $market->quote_currency)
                    ->setMarketType('SPOT')
                    ->setQuantity($spotTrade->quantity)
                    ->setOrderType('market')
                    ->setCurrency($market->base_currency)
            );

            if ($response->isDone()) {
                $spotTrade->update([
                    'ref_exchange_sell_status' => RefExchangeSellStatusEnum::COMPLETED,
                ]);

                $spotTrade->refExchangeTransaction()->create([
                    'order_id' => $response->getOrderId(),
                    'exchange_id' => $exchange->id,
                    'admin_id' => $adminId,
                    'market' => $response->getMarket(),
                    'currency_symbol' => $response->getCurrencySymbol(),
                    'amount' => $response->getAmount(),
                    'fee' => $response->getDiscountFee(),
                    'filled_amount' => $response->getFilledAmount(),
                    'side' => 'sell',
                    'response' => json_encode($response->getResponseBody()),
                ]);

                $systemUserId = config('bitexroom.user_id');
                $feeCurrency = $response->getFeeCurrency() ?? $this->getFeeCurrencyForExchange($exchange->slug);

                $feeWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $feeCurrency],
                    ['balance' => 0, 'available_balance' => 0]
                );
                $quoteCurrencyWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $market->quote_currency],
                    ['balance' => 0, 'available_balance' => 0]
                );
                $baseCurrencyWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $market->base_currency],
                    ['balance' => 0, 'available_balance' => 0]
                );

                $feeMarket = $this->marketRepository->getMarketBySymbol($feeCurrency, 'USDT');
                $feePrice = $feeMarket ? $feeMarket->activeExchangePrice->price : 0;

                if ((float)$response->getDiscountFee() > 0) {
                    Transaction::create([
                        'user_id' => $systemUserId,
                        'wallet_id' => $feeWallet->id,
                        'spot_trade_id' => $spotTrade->id,
                        'admin_id' => $adminId,
                        'amount' => -$response->getDiscountFee(),
                        'balance' => $feeWallet->balance - $response->getDiscountFee(),
                        'coin_price' => $feeCurrency === 'USDT' ? "1" : $feePrice,
                        'exchange_id' => $exchange->id,
                        'type' => TransactionTypeEnum::REF_EXCHANGE,
                        'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_SELL_FEE,
                        'status' => TransactionStatusEnum::SUCCESS,
                        'description' => sprintf(
                            'کارمزد فروش اسپات %s به مقدار %s در صرافی مرجع (%s) - دستی توسط ادمین',
                            $feeCurrency,
                            formatNumberTrimZeros((float)$response->getDiscountFee()),
                            $exchange->name
                        ),
                    ]);
                }

                $quoteAmount = $response->getFilledValue();
                if ($feeCurrency === $market->quote_currency && (float)$response->getDiscountFee() > 0) {
                    $quoteAmount = bcsub($quoteAmount, $response->getDiscountFee(), 8);
                }

                $quoteCoinPrice = "1";
                if ($market->quote_currency !== 'USDT') {
                    $quoteMarket = $this->marketRepository->getMarketBySymbol($market->quote_currency, 'USDT');
                    $quoteCoinPrice = $quoteMarket ? $quoteMarket->activeExchangePrice->price : "0";
                }

                Transaction::create([
                    'user_id' => $systemUserId,
                    'wallet_id' => $quoteCurrencyWallet->id,
                    'spot_trade_id' => $spotTrade->id,
                    'admin_id' => $adminId,
                    'amount' => $quoteAmount,
                    'balance' => $quoteCurrencyWallet->balance + (float)$quoteAmount,
                    'coin_price' => $quoteCoinPrice,
                    'exchange_id' => $exchange->id,
                    'type' => TransactionTypeEnum::REF_EXCHANGE,
                    'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_SELL,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => sprintf(
                        'دریافت %s به مقدار %s از فروش اسپات دستی در صرافی مرجع (%s)',
                        $market->quote_currency,
                        formatNumberTrimZeros((float)$quoteAmount),
                        $exchange->name
                    ),
                ]);
                $quoteCurrencyWallet->increment('balance', (float)$quoteAmount);

                Transaction::create([
                    'user_id' => $systemUserId,
                    'wallet_id' => $baseCurrencyWallet->id,
                    'spot_trade_id' => $spotTrade->id,
                    'admin_id' => $adminId,
                    'amount' => -$response->getFilledAmount(),
                    'balance' => $baseCurrencyWallet->balance - (float)$response->getFilledAmount(),
                    'coin_price' => $market->activeExchangePrice->price ?? "0",
                    'exchange_id' => $exchange->id,
                    'type' => TransactionTypeEnum::REF_EXCHANGE,
                    'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_SELL,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => sprintf(
                        'فروش اسپات دستی %s به مقدار %s در صرافی مرجع (%s)',
                        $market->base_currency,
                        formatNumberTrimZeros((float)$response->getFilledAmount()),
                        $exchange->name
                    ),
                ]);
                $baseCurrencyWallet->decrement('balance', (float)$response->getFilledAmount());

                return resolve(TriggerRefExchangeSellResponseDTO::class)
                    ->setSuccess(true)
                    ->setMessage(sprintf(
                        'فروش %s %s در صرافی %s با موفقیت انجام شد.',
                        formatNumberTrimZeros((float)$spotTrade->quantity),
                        $market->base_currency,
                        $exchange->name
                    ));
            } else {
                $errorMessage = $this->refExchangeErrorMessage($response, $exchange);

                $spotTrade->update([
                    'ref_exchange_sell_status' => RefExchangeSellStatusEnum::FAILED,
                ]);

                return resolve(TriggerRefExchangeSellResponseDTO::class)
                    ->setSuccess(false)
                    ->setMessage($errorMessage);
            }
        } catch (Throwable $exception) {
            report($exception);

            $spotTrade->update([
                'ref_exchange_sell_status' => RefExchangeSellStatusEnum::FAILED,
            ]);

            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('خطا در ارتباط با صرافی مرجع: ' . $exception->getMessage());
        }
    }

    /**
     * Manual market buy on the reference exchange for a spot trade where the user
     * bought from the bot and the automatic buy did not complete.
     */
    public function triggerRefExchangeBuyForSpotTrade(int $spotTradeId, ?int $adminId = null): TriggerRefExchangeSellResponseDTO
    {
        $spotTrade = SpotTrade::with(['market.activeExchangePrice.exchange'])->findOrFail($spotTradeId);

        if ($spotTrade->ref_exchange_sell_status !== RefExchangeSellStatusEnum::PENDING) {
            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('این معامله در وضعیت مناسب برای خرید در صرافی مرجع نیست.');
        }

        $market = $spotTrade->market;
        $exchange = $this->exchangeRepository->getActiveExchange();

        if (!$exchange) {
            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('صرافی مرجع برای این بازار یافت نشد.');
        }

        try {
            $asset = AssetFactory::make($exchange->slug);

            $response = $asset->placeOrder(
                resolve(BuyDTORequest::class)
                    ->setSide('buy')
                    ->setMarket($market->base_currency . $market->quote_currency)
                    ->setMarketType('SPOT')
                    ->setQuantity($spotTrade->quantity)
                    ->setOrderType('market')
                    ->setCurrency($market->base_currency)
            );

            if ($response->isDone()) {
                $spotTrade->update([
                    'ref_exchange_sell_status' => RefExchangeSellStatusEnum::COMPLETED,
                ]);

                $spotTrade->refExchangeTransaction()->create([
                    'order_id' => $response->getOrderId(),
                    'exchange_id' => $exchange->id,
                    'admin_id' => $adminId,
                    'market' => $response->getMarket(),
                    'currency_symbol' => $response->getCurrencySymbol(),
                    'amount' => $response->getAmount(),
                    'fee' => $response->getDiscountFee(),
                    'filled_amount' => $response->getFilledAmount(),
                    'side' => 'buy',
                    'response' => json_encode($response->getResponseBody()),
                ]);

                $systemUserId = config('bitexroom.user_id');
                $feeCurrency = $response->getFeeCurrency() ?? $this->getFeeCurrencyForExchange($exchange->slug);

                $feeWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $feeCurrency],
                    ['balance' => 0, 'available_balance' => 0]
                );
                $quoteCurrencyWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $market->quote_currency],
                    ['balance' => 0, 'available_balance' => 0]
                );
                $baseCurrencyWallet = Wallet::firstOrCreate(
                    ['user_id' => $systemUserId, 'currency_symbol' => $market->base_currency],
                    ['balance' => 0, 'available_balance' => 0]
                );

                $feeMarket = $this->marketRepository->getMarketBySymbol($feeCurrency, 'USDT');
                $feePrice = $feeMarket ? $feeMarket->activeExchangePrice->price : 0;

                if ((float)$response->getDiscountFee() > 0) {
                    Transaction::create([
                        'user_id' => $systemUserId,
                        'wallet_id' => $feeWallet->id,
                        'spot_trade_id' => $spotTrade->id,
                        'admin_id' => $adminId,
                        'amount' => -$response->getDiscountFee(),
                        'balance' => $feeWallet->balance - $response->getDiscountFee(),
                        'coin_price' => $feeCurrency === 'USDT' ? "1" : $feePrice,
                        'exchange_id' => $exchange->id,
                        'type' => TransactionTypeEnum::REF_EXCHANGE,
                        'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_BUY_FEE,
                        'status' => TransactionStatusEnum::SUCCESS,
                        'description' => sprintf(
                            'کارمزد خرید اسپات %s به مقدار %s در صرافی مرجع (%s) - دستی توسط ادمین',
                            $feeCurrency,
                            formatNumberTrimZeros((float)$response->getDiscountFee()),
                            $exchange->name
                        ),
                    ]);
                }

                $quoteAmount = $response->getFilledValue();
                if ($feeCurrency === $market->quote_currency && (float)$response->getDiscountFee() > 0) {
                    $quoteAmount = bcsub($quoteAmount, $response->getDiscountFee(), 8);
                }

                $quoteCoinPrice = "1";
                if ($market->quote_currency !== 'USDT') {
                    $quoteMarket = $this->marketRepository->getMarketBySymbol($market->quote_currency, 'USDT');
                    $quoteCoinPrice = $quoteMarket ? $quoteMarket->activeExchangePrice->price : "0";
                }

                Transaction::create([
                    'user_id' => $systemUserId,
                    'wallet_id' => $quoteCurrencyWallet->id,
                    'spot_trade_id' => $spotTrade->id,
                    'admin_id' => $adminId,
                    'amount' => -$quoteAmount,
                    'balance' => $quoteCurrencyWallet->balance - (float)$quoteAmount,
                    'coin_price' => $quoteCoinPrice,
                    'exchange_id' => $exchange->id,
                    'type' => TransactionTypeEnum::REF_EXCHANGE,
                    'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_BUY,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => sprintf(
                        'استفاده %s به مقدار %s برای خرید اسپات دستی از صرافی مرجع (%s)',
                        $market->quote_currency,
                        formatNumberTrimZeros((float)$quoteAmount),
                        $exchange->name
                    ),
                ]);
                $quoteCurrencyWallet->decrement('balance', (float)$quoteAmount);

                $receivedBase = $response->getFilledAmount();
                if ($feeCurrency === $market->base_currency && (float)$response->getDiscountFee() > 0) {
                    $receivedBase = bcsub($receivedBase, $response->getDiscountFee(), 8);
                }

                Transaction::create([
                    'user_id' => $systemUserId,
                    'wallet_id' => $baseCurrencyWallet->id,
                    'spot_trade_id' => $spotTrade->id,
                    'admin_id' => $adminId,
                    'amount' => $receivedBase,
                    'balance' => $baseCurrencyWallet->balance + (float)$receivedBase,
                    'coin_price' => $market->activeExchangePrice->price ?? "0",
                    'exchange_id' => $exchange->id,
                    'type' => TransactionTypeEnum::REF_EXCHANGE,
                    'subtype' => TransactionSubTypeEnum::REF_EXCHANGE_BUY,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => sprintf(
                        'خرید اسپات دستی %s به مقدار %s از صرافی مرجع (%s)',
                        $market->base_currency,
                        formatNumberTrimZeros((float)$receivedBase),
                        $exchange->name
                    ),
                ]);
                $baseCurrencyWallet->increment('balance', (float)$receivedBase);

                return resolve(TriggerRefExchangeSellResponseDTO::class)
                    ->setSuccess(true)
                    ->setMessage(sprintf(
                        'خرید %s %s در صرافی %s با موفقیت انجام شد.',
                        formatNumberTrimZeros((float)$spotTrade->quantity),
                        $market->base_currency,
                        $exchange->name
                    ));
            }

            $errorMessage = $this->refExchangeErrorMessage($response, $exchange, 'buy');

            $spotTrade->update([
                'ref_exchange_sell_status' => RefExchangeSellStatusEnum::FAILED,
            ]);

            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage($errorMessage);
        } catch (Throwable $exception) {
            report($exception);

            $spotTrade->update([
                'ref_exchange_sell_status' => RefExchangeSellStatusEnum::FAILED,
            ]);

            return resolve(TriggerRefExchangeSellResponseDTO::class)
                ->setSuccess(false)
                ->setMessage('خطا در ارتباط با صرافی مرجع: ' . $exception->getMessage());
        }
    }

    private function refExchangeErrorMessage(BuyDTOResponse $response, Exchange $exchange, string $side = 'sell'): string
    {
        $action = $side === 'buy' ? 'خرید' : 'فروش';
        $message = match ($response->getSpotStatus()) {
            SpotStatusEnum::NotEnoughBalance => "موجودی کافی در صرافی مرجع ({$exchange->name}) وجود ندارد.",
            SpotStatusEnum::AmountTooSmall => "مقدار سفارش کمتر از حداقل مجاز صرافی مرجع ({$exchange->name}) است.",
            SpotStatusEnum::PriceDifferenceTooLarge => "اختلاف قیمت در صرافی مرجع ({$exchange->name}) بیش از حد مجاز است.",
            SpotStatusEnum::ConnectionLosses => "خطا در اتصال به صرافی مرجع ({$exchange->name}).",
            default => "ثبت سفارش {$action} در صرافی مرجع ({$exchange->name}) ناموفق بود.",
        };

        $detail = trim((string) $response->getErrorMessage());
        if ($detail !== '') {
            // Not every exchange adapter sets an error code on failure.
            $code = (int) rescue(fn () => $response->getErrorCode(), 0, false);
            $message .= ' پیام صرافی: ' . $detail . ($code !== 0 ? " (کد {$code})" : '');
        }

        return $message;
    }

    /**
     * Get the fee currency for a specific exchange
     */
    private function getFeeCurrencyForExchange(string $exchangeName): string
    {
        return config("exchanges.{$exchangeName}.fee_currency", 'USDT');
    }
}
