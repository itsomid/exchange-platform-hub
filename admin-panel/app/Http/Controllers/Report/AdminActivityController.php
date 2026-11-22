<?php

namespace App\Http\Controllers\Report;

use App\Exports\AdminActivityExport;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\User;
use App\Services\AdminActivity\AdminActivityQuery;
use App\Services\AdminActivity\AdminActivityRow;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class AdminActivityController extends Controller
{
    public function __construct(private AdminActivityQuery $activities) {}

    public function index(Request $request)
    {
        $this->normalizeCurrencyFilter();

        return view('dashboard.report.admin_activity.index', [
            'activities' => $this->activities->paginate($this->filters($request)),
            'admins' => Admin::query()->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name']),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('symbol')->get(),
            'selectedUser' => $request->filled('user') ? User::query()->find($request->input('user')) : null,
        ]);
    }

    public function excelExport(Request $request)
    {
        $this->normalizeCurrencyFilter();
        $filters = $this->filters($request);
        $total = $this->activities->count($filters);

        if ($total > 100000) {
            return redirect()->back()->with('error', 'تعداد رکوردها بیش از حد مجاز است ('.number_format($total).' رکورد). لطفاً فیلترهای بیشتری اعمال کنید. (حداکثر: 100,000 رکورد)');
        }

        $rows = $this->activities->collect($filters)->map(fn (AdminActivityRow $row) => [
            $row->occurredAt,
            $row->adminName,
            $row->actionLabel,
            $row->userLabel ?? '—',
            $row->currency ?? '—',
            $row->amount ?? '—',
            $row->description ?? '—',
            $row->statusLabel,
        ]);

        return Excel::download(
            new AdminActivityExport($rows),
            'admin-activity_'.now()->format('Y-m-d_H-i-s').'.xlsx'
        );
    }

    private function filters(Request $request): array
    {
        return $request->only([
            'admin_id',
            'action',
            'user',
            'from_date',
            'to_date',
            'currency',
            'amount_min',
            'amount_max',
        ]);
    }

    private function normalizeCurrencyFilter(): void
    {
        if (request()->filled('currency') && ctype_digit((string) request('currency'))) {
            $selectedCurrency = Currency::query()->find((int) request('currency'));
            if ($selectedCurrency) {
                request()->merge(['currency' => $selectedCurrency->symbol]);
            }
        }
    }
}
