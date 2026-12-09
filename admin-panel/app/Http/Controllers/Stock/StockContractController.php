<?php

namespace App\Http\Controllers\Stock;

use App\Data\FileStoragePaths;
use App\Enums\StockContractStatusEnum;
use App\Enums\StockTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Stock\StockContractStoreRequest;
use App\Http\Requests\Stock\StockContractUpdateRequest;

use App\Models\Stock;
use App\Models\StockContract;
use App\Models\Transaction;
use App\Models\User;
use App\Repositories\Interfaces\WalletRepositoryInterface;
use App\Services\Wallet\WalletService;
use App\Services\Stock\StockService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class StockContractController extends Controller
{
    protected $walletService;
    protected $walletRepository;
    protected $stockService;
    protected $exchangeUserId;

    public function __construct(
        WalletService $walletService,
        WalletRepositoryInterface $walletRepository,
        StockService $stockService,
    ) {
        $this->exchangeUserId = config('bitexroom.user_id', 1);
        $this->walletService = $walletService;
        $this->walletRepository = $walletRepository;
        $this->stockService = $stockService;
    }

    public function index()
    {
        $query = StockContract::filterBy(request()->all())
            ->with(['user', 'stock', 'transactions']);

        // Handle sorting by created_at
        if (request()->has('sortByCreatedAt')) {
            $sortDirection = request()->input('sortByCreatedAt', 'desc');
            $query->orderBy('created_at', $sortDirection);
        } else {
            // Default sorting by created_at desc
            $query->orderBy('created_at', 'desc');
        }

        // Get paginated contracts
        $contracts = $query->paginate(50);

        // Calculate statistics from all contracts (not just paginated ones)
        $allContracts = StockContract::all();
        $totalContracts = $allContracts->count();

        $activeAmount = $allContracts->where('contract_status', StockContractStatusEnum::ACTIVE)->sum('total_value');
        $soldContracts = $allContracts->where('contract_status', StockContractStatusEnum::SOLD)->count();
        $canceledContracts = $allContracts->where('contract_status', StockContractStatusEnum::CANCELED)->count();

        $soldAmount = $allContracts->where('contract_status', StockContractStatusEnum::SOLD)->sum('total_value');
        $canceledAmount = $allContracts->where('contract_status', StockContractStatusEnum::CANCELED)->sum('total_value');

        $cancellationSoldFees = $allContracts->filter(function ($contract) {
            return in_array($contract->contract_status, [StockContractStatusEnum::SOLD, StockContractStatusEnum::CANCELED]);
        })->sum('cancellation_fee');

        return view('dashboard.stock_contract.index', [
            'contracts' => $contracts,
            'totalContracts' => $totalContracts,
            'activeAmount' => $activeAmount,
            'soldContracts' => $soldContracts,
            'canceledContracts' => $canceledContracts,
            'soldAmount' => $soldAmount,
            'canceledAmount' => $canceledAmount,
            'cancellationSoldFees' => $cancellationSoldFees,
        ]);
    }

    public function create()
    {
        $stocks = Stock::where('status', 'active')->get();
        $users = User::all();
        return view('dashboard.stock_contract.create', compact('stocks', 'users'));
    }

    /**
     * Call external API to generate contract PDF
     * @param int $contractId
     * @return string|null  PDF path or null on failure
     */
    private function callExternalPdfApi($contractId, $userId)
    {
        $baseUrl = config('bitexroom.contracts.base_url');
        $url = $baseUrl . "/api/v1/stocks/contracts/{$contractId}/generate-pdf";

        $token = User::find($userId)->generateAccessToken(5, 'stock_pdf');
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $token,
            ])->post($url);

            if ($response->successful() && isset($response->json()['filename'])) {
                return $response->json()['filename'];
            } else {
                Log::error('PDF API error', ['response' => $response->body()]);
            }
        } catch (\Exception $e) {
            Log::error('PDF API exception', ['error' => $e->getMessage()]);
        }
        return null;
    }

    public function store(StockContractStoreRequest $request)
    {
        $stock = Stock::findOrFail($request['stock_id']);
        $totalValue = $stock->value * $request['amount'];

        // Check if available quantity is sufficient
        if ($stock->available_quantity < $request['amount']) {
            return redirect()->back()->withErrors(['amount' => 'تعداد سهام موجود کافی نیست. موجودی فعلی: ' . $stock->available_quantity]);
        }

        $wallet = $this->walletRepository->getOneByCurrency('USDT', $request['user_id']);
        $ExchangeWallet = $this->walletRepository->getExchangeWallet('USDT');

        $contractData = [
            'user_id' => $request['user_id'],
            'stock_id' => $request['stock_id'],
            'contract_number' => StockContract::generateContractNumber(),
            'amount' => $request['amount'],
            'total_value' => $totalValue,
            'contract_status' => $request['contract_status'],
            'cancellation_fee' => $stock->calculateCancellationFeeAmount($totalValue),
            'description' => $request['description'],
        ];



        if ($stock->type !== StockTypeEnum::GIFT) {
            $hasBalance = $this->walletService->checkBalance($request['user_id'], 'USDT', $totalValue);
            if (!$hasBalance) {
                return redirect()->back()->withErrors(['balance' => 'موجودی کیف پول کاربر کافی نیست.']);
            }

            $contract = StockContract::create($contractData);

            Transaction::create([
                'user_id' => $request['user_id'],
                'wallet_id' => $wallet->id,
                'admin_id' => auth()->user()->id,
                'stock_contract_id' => $contract->id,
                'amount' => -$totalValue,
                'balance' => $wallet->balance,
                'coin_price' => "1",
                'type' => TransactionTypeEnum::BUY,
                'subtype' => TransactionSubTypeEnum::STOCK,
                'status' => TransactionStatusEnum::SUCCESS,
                'description' => 'خرید سهام توسط ادمین (#' . auth()->user()->id . '-' . auth()->user()->fullname() . ') - شماره قرارداد: ' . $contract->contract_number,
            ]);
            $this->walletService->decreaseBalance($request['user_id'], 'USDT', $totalValue);


            Transaction::create([
                'user_id' => $this->exchangeUserId,
                'wallet_id' => $ExchangeWallet->id,
                'admin_id' => auth()->user()->id,
                'stock_contract_id' => $contract->id,
                'amount' => $totalValue,
                'balance' => $ExchangeWallet->balance,
                'coin_price' => "1",
                'type' => TransactionTypeEnum::SELL,
                'subtype' => TransactionSubTypeEnum::STOCK,
                'status' => TransactionStatusEnum::SUCCESS,
                'description' => 'خرید سهام توسط ادمین (#' . auth()->user()->id . '-' . auth()->user()->fullname() . ') - شماره قرارداد: ' . $contract->contract_number,
            ]);

            $this->walletService->increaseBalance($this->exchangeUserId, 'USDT', $totalValue);
        } else {
            $contract = StockContract::create($contractData);
            $rewardWallet = $this->walletRepository->getOrCreateWallet((int) $request['user_id'], 'USDT');
            Transaction::create([
                'user_id' => $request['user_id'],
                'wallet_id' => $rewardWallet->id,
                'admin_id' => auth()->id(),
                'stock_contract_id' => $contract->id,
                'amount' => 0,
                'balance' => $rewardWallet->balance,
                'coin_price' => '1',
                'type' => TransactionTypeEnum::REWARD,
                'subtype' => TransactionSubTypeEnum::STOCK,
                'status' => TransactionStatusEnum::SUCCESS,
                'description' => 'پاداش سهام به شماره قرارداد '.$contract->contract_number,
            ]);
        }

        // Decrease available quantity after successful contract creation
        $stock->decrement('available_quantity', $request['amount']);

        // Generate PDF using external API
        $generatedPdfFilename    = $this->callExternalPdfApi($contract->id, $request['user_id']);

        if ($generatedPdfFilename) {
            $contract->update(['contract_file' => $generatedPdfFilename]);
        } else {
            Log::error('Failed to generate PDF for contract: ' . $contract->id);
            return redirect()->back()->withErrors(['pdf' => 'خطا در ایجاد فایل قرارداد.']);
        }

        return redirect()->route('admin.stock-contract.index')->with('success', 'قرارداد با موفقیت ایجاد شد.');
    }

    public function show(StockContract $stockContract)
    {
        $stockContract->load(['user', 'stock']);


        return view('dashboard.stock_contract.show', compact('stockContract'));
    }

    /**
     * Generate contract PDF if it doesn't exist
     *
     * @param StockContract $stockContract
     * @return \Illuminate\Http\RedirectResponse
     */
    public function generateContractPdfIfNotExists(StockContract $stockContract)
    {
        if ($stockContract->contract_file) {
            $fileUrl = FileStoragePaths::CONTRACT_DOWNLOAD_URL($stockContract->contract_file);
            $response = Http::head($fileUrl);
            if ($response->ok()) {
                return redirect()->back()->with('success', 'فایل قرارداد موجود است');
            }
        }

        $generatedPdfFilename = $this->callExternalPdfApi($stockContract->id, $stockContract->user_id);

        if ($generatedPdfFilename) {
            $stockContract->update(['contract_file' => $generatedPdfFilename]);
            return redirect()->back()->with('success', 'فایل با موفقیت بازسازی شد');
        } else {
            Log::error('Failed to generate PDF for contract: ' . $stockContract->id);
            return redirect()->back()->withErrors(['pdf' => 'خطا در بازسازی فایل قرارداد']);
        }
    }

    public function edit(StockContract $stockContract)
    {
        $stocks = Stock::where('status', 'active')->get();
        $users = User::all();
        return view('dashboard.stock_contract.edit', compact('stockContract', 'stocks', 'users'));
    }

    public function update(StockContractUpdateRequest $request, StockContract $stockContract)
    {
        $updateData = [
            'contract_status' => $request['contract_status'],
            'description' => $request['description'],
        ];

        // Handle status changes and timestamps
        if ($request['contract_status'] === 'canceled' && $stockContract->contract_status !== StockContractStatusEnum::CANCELED) {
            $updateData['cancelled_at'] = now();

            // Check if stock type is GIFT
            $stock = $stockContract->stock;
            if ($stock && $stock->type === StockTypeEnum::GIFT) {
                // For GIFT type, do not perform any transaction or wallet operation
                $stockContract->update($updateData);
                return redirect()->route('admin.stock-contract.index')->with('success', 'قرارداد با موفقیت بروزرسانی شد.');
            }

            // Refund logic for non-GIFT
            $deductFee = isset($request['deduct_cancellation_fee']);
            $refundAmount = $deductFee ? ($stockContract->total_value - $stockContract->cancellation_fee) : $stockContract->total_value;
            if ($refundAmount > 0) {
                $user = $stockContract->user;
                $wallet = $this->walletRepository->getOneByCurrency('USDT', $user->id);
                $ExchangeWallet = $this->walletRepository->getExchangeWallet('USDT');

                // Create transaction record for refund
                Transaction::create([
                    'user_id' => $user->id,
                    'wallet_id' => $wallet->id,
                    'admin_id' => auth()->user()->id,
                    'stock_contract_id' => $stockContract->id,
                    'amount' => $refundAmount,
                    'balance' => $wallet->balance,
                    'coin_price' => "1",
                    'type' => TransactionTypeEnum::SELL,
                    'subtype' => TransactionSubTypeEnum::STOCK,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => 'بازگشت وجه ابطال قرارداد سهام ' . $stockContract->contract_number,
                ]);
                $this->walletService->increaseBalance($user->id, 'USDT', $refundAmount);

                Transaction::create([
                    'user_id' => $this->exchangeUserId,
                    'wallet_id' => $ExchangeWallet->id,
                    'admin_id' => auth()->user()->id,
                    'stock_contract_id' => $stockContract->id,
                    'amount' => -$refundAmount,
                    'balance' => $ExchangeWallet->balance,
                    'coin_price' => "1",
                    'type' => TransactionTypeEnum::BUY,
                    'subtype' => TransactionSubTypeEnum::STOCK,
                    'status' => TransactionStatusEnum::SUCCESS,
                    'description' => 'بابت لغو سهام توسط ادمین (#' . auth()->user()->id . '-' . auth()->user()->fullname() . ') - شماره قرارداد: ' . $stockContract->contract_number,
                ]);
                $this->walletService->decreaseBalance($this->exchangeUserId, 'USDT', $refundAmount);


                if ($deductFee) {
                    Transaction::create([
                        'user_id' => $this->exchangeUserId,
                        'wallet_id' => $ExchangeWallet->id,
                        'admin_id' => auth()->user()->id,
                        'stock_contract_id' => $stockContract->id,
                        'amount' => $stockContract->cancellation_fee,
                        'balance' => $ExchangeWallet->balance,
                        'coin_price' => "1",
                        'type' => TransactionTypeEnum::FEE,
                        'subtype' => TransactionSubTypeEnum::STOCK,
                        'status' => TransactionStatusEnum::SUCCESS,
                        'description' => 'کارمزد ابطال قرارداد ' . $stockContract->contract_number,
                    ]);
                    $this->walletService->increaseBalance($this->exchangeUserId, 'USDT', $stockContract->cancellation_fee);
                }
            }
        }
        $stockContract->update($updateData);

        return redirect()->route('admin.stock-contract.index')->with('success', 'قرارداد با موفقیت بروزرسانی شد.');
    }
}
