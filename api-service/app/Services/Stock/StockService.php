<?php

namespace App\Services\Stock;

use App\Models\StockContract;
use App\Models\User;
use App\Repositories\Interfaces\WalletRepositoryInterface;
use App\Repositories\Stock\StockRepositoryInterface;
use Illuminate\Support\Facades\DB;
use App\Exceptions\V1\Wallet\InsufficientBalanceException;
use App\Exceptions\V1\Stock\InvalidContractException;
use App\Exceptions\V1\Stock\InsufficientStockQuantityException;
use App\Exceptions\V1\Stock\ContractPdfGenerationFailedException;
use App\Services\Wallet\WalletService;
use ZanySoft\LaravelPDF\Facades\PDF;
use Mpdf\Output\Destination;
use App\Repositories\Interfaces\TransactionRepositoryInterface;
use App\Repositories\DTO\Transaction\CreateTransactionRequestDTO;
use App\Enums\TransactionTypeEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\StockTypeEnum;

class StockService
{
    public function __construct(
        private readonly StockRepositoryInterface $stockRepository,
        private readonly WalletRepositoryInterface $walletRepository,
        private readonly WalletService $walletService,
        private readonly TransactionRepositoryInterface $transactionRepository
    ) {}

    public function getUserPortfolio(User $user): array
    {
        $contracts = $this->stockRepository->getUserContracts($user);
        $totalValue = $this->stockRepository->getUserPortfolioValue($user);

        return [
            'contracts' => $contracts,
            'total_value' => $totalValue
        ];
    }

    public function purchaseStock(User $user, array $data)
    {
        return DB::transaction(function () use ($user, $data) {
            // Check wallet balance
            $stock = $this->stockRepository->getStockById($data['stock_id']);
            $totalValue = $data['amount'] * $stock->value;
            
            // Check if available quantity is sufficient
            if ($stock->available_quantity < $data['amount']) {
                throw new InsufficientStockQuantityException(
                    trans('exceptions.' . InsufficientStockQuantityException::class, ['available' => $stock->available_quantity])
                );
            }
            
            $hasBalance = $this->walletService->checkBalance($user->id, 'USDT', $totalValue);
            if (!$hasBalance) {
                throw new InsufficientBalanceException(trans('exceptions.' . InsufficientBalanceException::class, ['currency' => 'USDT']));
            }
            $ExchangeWallet = $this->walletRepository->getOneByCurrency('USDT', config('bitexroom.user_id'));
            $stockContract = $this->stockRepository->createContract(
                user: $user,
                amount: $data['amount'],
                stock: $stock,
                totalValue: $totalValue
            );
            $walletBaseCurrency = $this->walletRepository->getOneByCurrency('USDT', $user->id);
            // create transaction
            $this->transactionRepository->create(
                resolve(CreateTransactionRequestDTO::class)
                    ->setUserId($user->id)
                    ->setType(TransactionTypeEnum::BUY)
                    ->setAmount(-$totalValue)
                    ->setCoinPrice(1)
                    ->setStatus(TransactionStatusEnum::SUCCESS)
                    ->setBalance($walletBaseCurrency->balance)
                    ->setDescription('خرید سهام به شماره قرارداد ' . $stockContract->contract_number)
                    ->setSubtype(TransactionSubTypeEnum::STOCK)
                    ->setWalletId($walletBaseCurrency->id)
                    ->setStockContractId($stockContract->id)
            );
            $this->walletService->decreaseBalance($user->id, 'USDT', $totalValue);

            $this->transactionRepository->create(
                resolve(CreateTransactionRequestDTO::class)
                    ->setUserId(config('bitexroom.user_id'))
                    ->setType(TransactionTypeEnum::SELL)
                    ->setWalletId($ExchangeWallet->id)
                    ->setStockContractId($stockContract->id)
                    ->setCoinPrice(1)
                    ->setAmount($totalValue)
                    ->setBalance($ExchangeWallet->balance)

                    ->setSubtype(TransactionSubTypeEnum::STOCK)
                    ->setStatus(TransactionStatusEnum::SUCCESS)
                    ->setDescription(
                        sprintf(
                            'بابت خرید سهام شماره %s توسط %s',
                            $stockContract->contract_number,
                            $user->fullname()
                        )
                    )
            );

            $this->walletService->increaseBalance(config('bitexroom.user_id'), 'USDT', $totalValue);

            // Decrease available quantity after successful contract creation
            $stock->decrement('available_quantity', $data['amount']);

            $generatedPdfPath = $this->generateContractPdf($stockContract, $stock);

            if ($generatedPdfPath) {
                $stockContract->update(['contract_file' => $generatedPdfPath]);
            } else {
                throw new ContractPdfGenerationFailedException(
                    trans('exceptions.' . ContractPdfGenerationFailedException::class)
                );
            }

            return $stockContract;
        });
    }

    /**
     * External purchase flow. Wallet balances are not changed.
     * Writes the stock ledger (user buy + exchange sell) so the contract has transactions.
     */
    public function purchaseStockExternal(User $user, array $data)
    {
        return DB::transaction(function () use ($user, $data) {
            $stock = $this->stockRepository->getStockById($data['stock_id']);
            $totalValue = $data['amount'] * $stock->value;

            // Ensure stock availability
            if ($stock->available_quantity < $data['amount']) {
                throw new InsufficientStockQuantityException(
                    trans('exceptions.' . InsufficientStockQuantityException::class, ['available' => $stock->available_quantity])
                );
            }

            $stockContract = $this->stockRepository->createContract(
                user: $user,
                amount: $data['amount'],
                stock: $stock,
                totalValue: $totalValue
            );

            if (!empty($data['description'])) {
                $stockContract->update(['description' => $data['description']]);
            }

            $this->recordExternalPurchaseTransactions(
                $user,
                $stockContract,
                isset($data['system_name']) ? (string) $data['system_name'] : null
            );

            // Decrease available stock quantity
            $stock->decrement('available_quantity', $data['amount']);

            // Generate and attach PDF
            $generatedPdfPath = $this->generateContractPdf($stockContract, $stock);
            if ($generatedPdfPath) {
                $stockContract->update(['contract_file' => $generatedPdfPath]);
            } else {
                throw new ContractPdfGenerationFailedException(
                    trans('exceptions.' . ContractPdfGenerationFailedException::class)
                );
            }

            return $stockContract;
        });
    }

    /**
     * Ledger rows for an external stock purchase. Wallet balances stay as they are.
     */
    private function recordExternalPurchaseTransactions(User $user, StockContract $stockContract, ?string $systemName): void
    {
        $exchangeUserId = (int) config('bitexroom.user_id');
        $userWallet = $this->walletRepository->getOrCreateWallet($user->id, 'USDT');
        $exchangeWallet = $this->walletRepository->getOneByCurrency('USDT', $exchangeUserId);

        if ($exchangeUserId < 1 || $exchangeWallet === null) {
            throw new \RuntimeException('کیف پول USDT صرافی برای ثبت تراکنش خرید سهام پیدا نشد.');
        }

        $amount = bcadd((string) $stockContract->total_value, '0', 8);
        $via = 'از طریق API خارجی'
            .(filled($systemName) ? ' ('.$systemName.')' : '');

        $this->transactionRepository->create(
            resolve(CreateTransactionRequestDTO::class)
                ->setUserId($user->id)
                ->setWalletId($userWallet->id)
                ->setStockContractId($stockContract->id)
                ->setType(TransactionTypeEnum::BUY)
                ->setSubtype(TransactionSubTypeEnum::STOCK)
                ->setStatus(TransactionStatusEnum::SUCCESS)
                ->setAmount(bcsub('0', $amount, 8))
                ->setCoinPrice('1')
                ->setBalance((string) $userWallet->balance)
                ->setDescription('خرید سهام به شماره قرارداد '.$stockContract->contract_number.' '.$via)
        );

        $this->transactionRepository->create(
            resolve(CreateTransactionRequestDTO::class)
                ->setUserId($exchangeUserId)
                ->setWalletId($exchangeWallet->id)
                ->setStockContractId($stockContract->id)
                ->setType(TransactionTypeEnum::SELL)
                ->setSubtype(TransactionSubTypeEnum::STOCK)
                ->setStatus(TransactionStatusEnum::SUCCESS)
                ->setAmount($amount)
                ->setCoinPrice('1')
                ->setBalance((string) $exchangeWallet->balance)
                ->setDescription(sprintf(
                    'بابت خرید سهام شماره %s توسط %s %s',
                    $stockContract->contract_number,
                    $user->fullname(),
                    $via
                ))
        );
    }

    public function sellStock(User $user, string $contractId): void
    {
        DB::transaction(function () use ($user, $contractId) {
            $stockContract = $this->stockRepository->getContractById($contractId);

            if (!$stockContract || $stockContract->user_id !== $user->id) {
                throw new InvalidContractException(
                    trans('exceptions.' . InvalidContractException::class)
                );
            }

            if ($stockContract->stock->type === StockTypeEnum::GIFT) {
                throw new InvalidContractException(
                    trans('exceptions.' . InvalidContractException::class)
                );
            }

            $returnAmount = $stockContract->total_value - $stockContract->cancellation_fee;
            if ($returnAmount > 0) {
                $user = $stockContract->user;
                $wallet = $this->walletRepository->getOneByCurrency('USDT', $user->id);

                // Lock ExchangeWallet for update to prevent race conditions
                $ExchangeWallet = $this->walletRepository->getWalletWithLock('USDT', config('bitexroom.user_id'));

                // Calculate balances manually to avoid cache issues
                $initialExchangeBalance = $ExchangeWallet->balance;
                $balanceAfterDecrease = $initialExchangeBalance - $returnAmount;


                // Create transaction record for user return
                $this->transactionRepository->create(
                    resolve(CreateTransactionRequestDTO::class)
                        ->setUserId($user->id)
                        ->setWalletId($wallet->id)
                        ->setStockContractId($stockContract->id)
                        ->setCoinPrice(1)
                        ->setAmount($returnAmount)
                        ->setBalance($wallet->balance)
                        ->setType(TransactionTypeEnum::SELL)
                        ->setSubtype(TransactionSubTypeEnum::STOCK)
                        ->setStatus(TransactionStatusEnum::SUCCESS)
                        ->setDescription('بازگشت وجه ابطال قرارداد سهام ' . $stockContract->contract_number)
                );

                $this->walletService->increaseBalance($user->id, 'USDT', $returnAmount);

                // Create transaction record for exchange decrease
                $this->transactionRepository->create(
                    resolve(CreateTransactionRequestDTO::class)
                        ->setUserId(config('bitexroom.user_id'))
                        ->setWalletId($ExchangeWallet->id)
                        ->setStockContractId($stockContract->id)
                        ->setCoinPrice(1)
                        ->setAmount(-$stockContract->total_value)
                        ->setBalance($initialExchangeBalance)
                        ->setType(TransactionTypeEnum::BUY)
                        ->setSubtype(TransactionSubTypeEnum::STOCK)
                        ->setStatus(TransactionStatusEnum::SUCCESS)
                        ->setDescription('کسر از حساب صرافی بابت ابطال قرارداد ' . $stockContract->contract_number)
                );

                $this->walletService->decreaseBalance(config('bitexroom.user_id'), 'USDT', $stockContract->total_value);

                // Create transaction record for cancellation fee
                $this->transactionRepository->create(
                    resolve(CreateTransactionRequestDTO::class)
                        ->setUserId(config('bitexroom.user_id'))
                        ->setWalletId($ExchangeWallet->id)
                        ->setStockContractId($stockContract->id)
                        ->setCoinPrice(1)
                        ->setAmount($stockContract->cancellation_fee)
                        ->setBalance($balanceAfterDecrease)
                        ->setType(TransactionTypeEnum::FEE)
                        ->setSubtype(TransactionSubTypeEnum::STOCK)
                        ->setStatus(TransactionStatusEnum::SUCCESS)
                        ->setDescription('کارمزد ابطال قرارداد ' . $stockContract->contract_number)
                );

                $this->walletService->increaseBalance(config('bitexroom.user_id'), 'USDT', $stockContract->cancellation_fee);

                $this->stockRepository->sellContract($stockContract);
            }
        });
    }


    public function generateContractPdf($contract, $stock, $filename = null)
    {
        try {

            // Font configuration
            $fontdata = [
                'iransans' => [
                    'R' => 'IRANSansWeb.ttf',
                    'B' => 'IRANSansWeb.ttf',
                    'I' => 'IRANSansWeb.ttf',
                    'BI' => 'IRANSansWeb.ttf',
                ]
            ];

            // Create PDF instance
            $pdf = PDF::make();
            $pdf->addCustomFont($fontdata, true);

            // Load the view
            $pdf->loadView('stock_contract.contract_pdf', [
                'contract' => $contract,
                'stock' => $stock,
            ]);

            // Generate filename if not provided
            if (!$filename) {
                $username = $contract->user->username ?? 'user';
                $filename = $username . '_' . $contract->contract_number . '.pdf';
            }

            // Ensure directory exists
            $directory = storage_path('app/public/contracts/stock');
            if (!file_exists($directory)) {
                mkdir($directory, 0755, true);
            }

            $filepath = storage_path('app/public/contracts/stock/' . $filename);

            // Save the PDF
            $pdf->Output($filepath, Destination::FILE);

            // Check if file was created successfully
            if (file_exists($filepath)) {
                return $filename; // Return just the filename for database storage
            }

            return false;
        } catch (\Exception $e) {
            \Log::error('Stock contract PDF generation failed: ' . $e->getMessage(), [
                'contract_id' => $contract->id ?? 'unknown',
                'stock_id' => $stock->id ?? 'unknown',
                'filename' => $filename
            ]);

            return false;
        }
    }

    /**
     * Generate and stream a stock contract PDF
     *
     * @param mixed $contract
     * @param mixed $stock
     * @param string $filename
     * @return \Illuminate\Http\Response
     */
    public function streamContractPdf($contract, $stock, $filename = null)
    {
        // Font configuration
        $fontdata = [
            'iransans' => [
                'R' => 'IRANSansWeb.ttf',
                'B' => 'IRANSansWeb.ttf',
                'I' => 'IRANSansWeb.ttf',
                'BI' => 'IRANSansWeb.ttf',
            ]
        ];

        // Create PDF instance
        $pdf = PDF::make();
        $pdf->addCustomFont($fontdata, true);

        // Load the view
        $pdf->loadView('dashboard.stock_contract.contract_pdf', [
            'contract' => $contract,
            'stock' => $stock,
        ]);

        // Generate filename if not provided
        if (!$filename) {
            $filename = 'contract_' . $contract->contract_number . '.pdf';
        }

        // Stream the PDF
        return $pdf->stream($filename);
    }

    /**
     * Get stock contract PDF file path
     *
     * @param string $filename
     * @return string
     */
    public function getContractPdfPath($filename)
    {
        return storage_path('app/public/contracts/stock/' . $filename);
    }

    /**
     * Check if stock contract PDF exists
     *
     * @param string $filename
     * @return bool
     */
    public function contractPdfExists($filename)
    {
        return file_exists($this->getContractPdfPath($filename));
    }

    /**
     * Delete stock contract PDF file
     *
     * @param string $filename
     * @return bool
     */
    public function deleteContractPdf($filename)
    {
        $filepath = $this->getContractPdfPath($filename);

        if (file_exists($filepath)) {
            return unlink($filepath);
        }

        return false;
    }
}
