@extends('dashboard.layout.master')
@section('title', 'گزارش اکشن‌ها')

@section('content')
    <div class="row g-4 mb-4">
        <div class="col-sm-6 col-xl-4">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-start justify-content-between">
                        <div class="content-left">
                            <span>تعداد اکشن‌ها</span>
                            <div class="d-flex align-items-center my-1">
                                <h4 class="mb-0 me-2">{{ number_format($activities->total()) }}</h4>
                            </div>
                        </div>
                        <span class="badge bg-label-primary rounded p-2">
                            <i class="fa-regular fa-clipboard-list fa-lg"></i>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if (session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <div class="card mb-4">
        <div class="card-body">
            <div class="card-title header-elements">
                <h5 class="m-0 me-2">فیلتر گزارش اکشن‌ها</h5>
                <div class="card-title-elements ms-auto">
                    <button type="button" class="btn btn-sm btn-outline-primary" id="toggleAdvancedFilter">
                        <i class="fas fa-chevron-down me-1"></i> نمایش فیلترهای پیشرفته
                    </button>
                </div>
            </div>
            <form action="{{ route('admin.admin-activity.index') }}" method="get" id="filterForm">
                <div class="row mb-3">
                    <div class="col-lg-3 col-md-4 col-sm-6 mb-2">
                        <label class="form-label" for="admin_id">ادمین:</label>
                        <select name="admin_id" class="form-select" id="admin_id">
                            <option value="">همه ادمین‌ها</option>
                            @foreach ($admins as $admin)
                                <option value="{{ $admin->id }}" @selected((string) request('admin_id') === (string) $admin->id)>
                                    {{ $admin->fullname() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-lg-3 col-md-4 col-sm-6 mb-2">
                        <label class="form-label" for="action">نوع اکشن:</label>
                        <select name="action" class="form-select" id="action">
                            <option value="">همه اکشن‌ها</option>
                            @foreach (\App\Enums\AdminActivityAction::cases() as $action)
                                <option value="{{ $action->value }}" @selected(request('action') === $action->value)>
                                    {{ $action->label() }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-lg-3 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="from_date">از تاریخ:</label>
                        <div class="input-group input-group-merge">
                            <span class="input-group-text"><i class="fa-regular fa-calendar"></i></span>
                            <input type="text" name="from_date" class="form-control" id="from_date" data-jdp
                                placeholder="جهت درج تاریخ کلیک کنید" autocomplete="off"
                                value="{{ request('from_date') }}">
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="to_date">تا تاریخ:</label>
                        <div class="input-group input-group-merge">
                            <span class="input-group-text"><i class="fa-regular fa-calendar"></i></span>
                            <input type="text" name="to_date" class="form-control" id="to_date" data-jdp
                                placeholder="جهت درج تاریخ کلیک کنید" autocomplete="off"
                                value="{{ request('to_date') }}">
                        </div>
                    </div>
                </div>
                <div class="row mb-3">
                    <div class="col-lg-6 col-md-8 col-sm-12 mb-2">
                        <label class="form-label" for="user">کاربر:</label>
                        <x-user-selection-component input-name="user" multiple="0"
                            selected="{{ $selectedUser?->id ?? '' }}"
                            selected-label="{{ $selectedUser ? '('.$selectedUser->id.'#) '.$selectedUser->fullname().' | '.$selectedUser->email : '' }}"></x-user-selection-component>
                    </div>
                    <div class="col-lg-6 col-md-4 col-sm-12 mb-2 d-flex align-items-end">
                        <div class="d-flex flex-wrap gap-1">
                            <button class="btn btn-success btn-sm" type="submit">
                                <i class="fas fa-search me-1"></i> اعمال فیلتر
                            </button>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="clearFilters">
                                <i class="fas fa-times me-1"></i> حذف فیلترها
                            </button>
                            <button type="button" class="btn btn-outline-info btn-sm" id="exportFiltered">
                                <i class="fas fa-file-excel me-1"></i> خروجی اکسل
                            </button>
                        </div>
                    </div>
                </div>
                <div class="row mb-3" id="advancedFilters" style="display: none;">
                    <div class="col-lg-4 col-md-6 col-sm-12 mb-2">
                        <label class="form-label" for="currency">رمز ارز:</label>
                        <x-currency-select
                            name="currency"
                            id="currency"
                            :currencies="$currencies"
                            :selected="$currencies->firstWhere('symbol', request('currency'))?->id ?? ''"
                            :required="false"
                            error="currency"
                            placeholder="همه ارزها"
                        />
                    </div>
                    <div class="col-lg-4 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="amount_min">حداقل مقدار:</label>
                        <input type="number" name="amount_min" class="form-control" id="amount_min"
                            step="0.00000001" min="0" value="{{ request('amount_min') }}">
                    </div>
                    <div class="col-lg-4 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="amount_max">حداکثر مقدار:</label>
                        <input type="number" name="amount_max" class="form-control" id="amount_max"
                            step="0.00000001" min="0" value="{{ request('amount_max') }}">
                    </div>
                </div>
                @if (request()->hasAny(['admin_id', 'action', 'user', 'from_date', 'to_date', 'currency', 'amount_min', 'amount_max']))
                    <div class="alert alert-info d-flex align-items-center flex-wrap">
                        <i class="fas fa-info-circle me-2"></i>
                        <span class="me-2">فیلترهای فعال:</span>
                        <div class="d-flex flex-wrap gap-1">
                            @if (request()->filled('admin_id'))
                                <span class="badge bg-primary">ادمین: {{ $admins->firstWhere('id', (int) request('admin_id'))?->fullname() ?? request('admin_id') }}</span>
                            @endif
                            @if (request()->filled('action'))
                                <span class="badge bg-primary">اکشن: {{ \App\Enums\AdminActivityAction::tryFrom(request('action'))?->label() ?? request('action') }}</span>
                            @endif
                            @if (request()->filled('user'))
                                <span class="badge bg-primary">کاربر: {{ $selectedUser?->email ?? request('user') }}</span>
                            @endif
                            @if (request()->filled('from_date'))
                                <span class="badge bg-primary">از: {{ request('from_date') }}</span>
                            @endif
                            @if (request()->filled('to_date'))
                                <span class="badge bg-primary">تا: {{ request('to_date') }}</span>
                            @endif
                            @if (request()->filled('currency'))
                                <span class="badge bg-primary">ارز: {{ request('currency') }}</span>
                            @endif
                            @if (request()->filled('amount_min'))
                                <span class="badge bg-primary">حداقل: {{ request('amount_min') }}</span>
                            @endif
                            @if (request()->filled('amount_max'))
                                <span class="badge bg-primary">حداکثر: {{ request('amount_max') }}</span>
                            @endif
                        </div>
                    </div>
                @endif
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>زمان</th>
                            <th>ادمین</th>
                            <th>اکشن</th>
                            <th>کاربر</th>
                            <th>ارز</th>
                            <th>مقدار</th>
                            <th>توضیح</th>
                            <th>وضعیت</th>
                            <th>لینک</th>
                        </tr>
                    </thead>
                    <tbody class="table-border-bottom-0">
                        @forelse ($activities as $activity)
                            <tr>
                                <td class="text-nowrap">{{ $activity->occurredAt }}</td>
                                <td>{{ $activity->adminName }}</td>
                                <td><span class="badge bg-label-primary">{{ $activity->actionLabel }}</span></td>
                                <td>
                                    @if ($activity->userUrl)
                                        <a class="text-heading" target="_blank" href="{{ $activity->userUrl }}">{{ $activity->userLabel }}</a>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>{{ $activity->currency ?? '—' }}</td>
                                <td class="font-number" dir="ltr">
                                    @if ($activity->amount === null)
                                        —
                                    @else
                                        <span class="{{ $activity->amountIsPositive ? 'text-success' : 'text-danger' }}">
                                            {{ formatNumberTrimZeros($activity->amount) }}
                                        </span>
                                    @endif
                                </td>
                                <td class="text-wrap" style="max-width: 280px;" title="{{ $activity->description }}">
                                    {{ $activity->description ?? '—' }}
                                </td>
                                <td><span class="badge bg-label-secondary">{{ $activity->statusLabel }}</span></td>
                                <td>
                                    @if ($activity->linkUrl)
                                        <a href="{{ $activity->linkUrl }}" target="_blank" class="btn btn-sm btn-outline-primary">
                                            {{ $activity->linkLabel }}
                                        </a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center">اکشنی یافت نشد.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="row mt-4">
                <div class="col-md-12">
                    {{ $activities->appends(request()->all())->links() }}
                </div>
            </div>
        </div>
    </div>
@endsection

@section('vendor-script')
    @parent
    @vite(['resources/assets/js/jalalidatepicker.js'])
    <script>
        $(document).ready(function () {
            function widenCurrencySelect() {
                $('.currency-select').each(function () {
                    $(this).next('.select2-container').css('width', '100%');
                });
            }

            $('#toggleAdvancedFilter').on('click', function () {
                const $section = $('#advancedFilters');
                if ($section.is(':visible')) {
                    $section.slideUp();
                    $(this).html('<i class="fas fa-chevron-down me-1"></i> نمایش فیلترهای پیشرفته');
                } else {
                    $section.slideDown(widenCurrencySelect);
                    $(this).html('<i class="fas fa-chevron-up me-1"></i> پنهان کردن فیلترهای پیشرفته');
                }
            });

            $('#clearFilters').on('click', function () {
                window.location.href = '{{ route('admin.admin-activity.index') }}';
            });

            $('#exportFiltered').on('click', function () {
                window.location.href = '{{ route('admin.admin-activity.excel-export') }}?' + $('#filterForm').serialize();
            });

            const hasAdvancedFilter = ['currency', 'amount_min', 'amount_max'].some(function (name) {
                const val = $('[name="' + name + '"]').val();
                return val && String(val).trim() !== '';
            });
            if (hasAdvancedFilter) {
                $('#advancedFilters').show();
                $('#toggleAdvancedFilter').html('<i class="fas fa-chevron-up me-1"></i> پنهان کردن فیلترهای پیشرفته');
                widenCurrencySelect();
            }
        });
    </script>
@endsection
