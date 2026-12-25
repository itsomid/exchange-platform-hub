<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\SweeperTransactionLog;
use App\Models\User;
use App\Services\Sweeper\CreateSweeperAccountingTransactionsService;
use App\Services\Sweeper\SyncSweeperTransactionsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class SweeperTransactionLogController extends Controller
{
    public function __construct(
        private readonly CreateSweeperAccountingTransactionsService $createAccountingTransactionsService,
        private readonly SyncSweeperTransactionsService $syncTransactionsService
    ) {
    }

    public function index(Request $request): View
    {
        $logs = SweeperTransactionLog::query()
            ->with(['transactions.wallet.currency', 'transactions.admin', 'transactions.user'])
            ->orderByDesc('broadcast_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $stats = [
            'total' => SweeperTransactionLog::count(),
            'last_synced_at' => SweeperTransactionLog::query()->max('synced_at'),
            'pending_accounting' => SweeperTransactionLog::query()
                ->where(function ($query) {
                    $query->whereNull('withdrawal_transaction_id')
                        ->orWhereNull('fee_transaction_id');
                })
                ->count(),
            'accounted' => SweeperTransactionLog::query()
                ->whereNotNull('withdrawal_transaction_id')
                ->whereNotNull('fee_transaction_id')
                ->count(),
        ];

        $exchangeUser = User::query()->find((int) config('bitexroom.user_id', 1));

        return view('dashboard.hd-wallet.sweeper-transactions.index', compact('logs', 'stats', 'exchangeUser'));
    }

    public function sync(): JsonResponse
    {
        try {
            $data = $this->syncTransactionsService->sync();
        } catch (\Throwable $e) {
            Log::error('Sweeper transaction sync failed', ['message' => $e->getMessage()]);

            // Not 502: Cloudflare replaces a 502 with its own page and hides this message
            return response()->json([
                'success' => false,
                'message' => 'خطا در همگام‌سازی: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => "همگام‌سازی انجام شد. دریافت: {$data['fetched']} | جدید: {$data['created']} | به‌روزرسانی: {$data['updated']}",
            'data' => $data,
        ]);
    }

    public function createAccountingTransactions(): JsonResponse
    {
        $adminId = auth('admin')->id();
        $result = $this->createAccountingTransactionsService->createForPendingLogs($adminId);

        return response()->json([
            'success' => true,
            'message' => sprintf(
                'ثبت تراکنش‌ها انجام شد. جدید: %d | ردشده: %d | ناموفق: %d',
                $result['created'],
                $result['skipped'],
                $result['failed']
            ),
            'data' => $result + [
                'pending_accounting' => SweeperTransactionLog::query()
                    ->where(function ($query) {
                        $query->whereNull('withdrawal_transaction_id')
                            ->orWhereNull('fee_transaction_id');
                    })
                    ->count(),
                'accounted' => SweeperTransactionLog::query()
                    ->whereNotNull('withdrawal_transaction_id')
                    ->whereNotNull('fee_transaction_id')
                    ->count(),
            ],
        ]);
    }

    public function createAccountingTransaction(SweeperTransactionLog $sweeperTransaction): JsonResponse
    {
        try {
            $result = $this->createAccountingTransactionsService->createForLog(
                $sweeperTransaction,
                auth('admin')->id()
            );

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
