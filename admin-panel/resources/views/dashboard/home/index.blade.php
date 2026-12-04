@extends('dashboard.layout.master')
@section('title', 'پیشخوان')
@section('content')
    {{-- Every box below loads on its own over AJAX (resources/assets/js/dashboard-modern.js). --}}
    <div class="dh">
        <div class="dh-header">
            <div>
                <h4 class="mb-1">پیشخوان</h4>
                <span class="text-muted small">وضعیت صرافی در یک نگاه</span>
            </div>
            <div class="d-flex align-items-center gap-3">
                <span class="dh-live"><span class="dh-live-dot"></span>بروزرسانی خودکار هر ۱ دقیقه</span>
                <button type="button" class="btn btn-sm btn-label-primary" id="dh-refresh">
                    <i class="fa fa-rotate me-1"></i> بروزرسانی
                </button>
            </div>
        </div>

        {{-- KPIs --}}
        <div class="row g-4 mb-4">
            <div class="col-xl-3 col-sm-6">
                <div class="card dh-card dh-kpi h-100">
                    <div class="card-body">
                        <div class="dh-kpi-head">
                            <span class="dh-icon bg-label-primary"><i class="fa fa-users"></i></span>
                            <span class="dh-kpi-label">کاربران</span>
                        </div>
                        <div id="kpi-users" class="dh-kpi-body">
                            <span class="dh-skeleton dh-skeleton-lg"></span>
                            <span class="dh-skeleton dh-skeleton-sm"></span>
                        </div>
                        <div id="spark-users" class="dh-spark"></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-sm-6">
                <div class="card dh-card dh-kpi h-100">
                    <div class="card-body">
                        <div class="dh-kpi-head">
                            <span class="dh-icon bg-label-info"><i class="fa fa-chart-column"></i></span>
                            <span class="dh-kpi-label">حجم معاملات امروز</span>
                        </div>
                        <div id="kpi-volume" class="dh-kpi-body">
                            <span class="dh-skeleton dh-skeleton-lg"></span>
                            <span class="dh-skeleton dh-skeleton-sm"></span>
                        </div>
                        <div id="spark-volume" class="dh-spark"></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-sm-6">
                <div class="card dh-card dh-kpi h-100">
                    <div class="card-body">
                        <div class="dh-kpi-head">
                            <span class="dh-icon bg-label-success"><i class="fa fa-sack-dollar"></i></span>
                            <span class="dh-kpi-label">درآمد امروز صرافی</span>
                        </div>
                        <div id="kpi-revenue" class="dh-kpi-body">
                            <span class="dh-skeleton dh-skeleton-lg"></span>
                            <span class="dh-skeleton dh-skeleton-sm"></span>
                        </div>
                        <div id="spark-revenue" class="dh-spark"></div>
                    </div>
                </div>
            </div>
            <div class="col-xl-3 col-sm-6">
                <div class="card dh-card dh-kpi h-100">
                    <div class="card-body">
                        <div class="dh-kpi-head">
                            <span class="dh-icon bg-label-warning"><i class="fa fa-wallet"></i></span>
                            <span class="dh-kpi-label">دارایی کاربران</span>
                        </div>
                        <div id="kpi-assets" class="dh-kpi-body">
                            <span class="dh-skeleton dh-skeleton-lg"></span>
                            <span class="dh-skeleton dh-skeleton-sm"></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Action center + cash flow --}}
        <div class="row g-4 mb-4">
            <div class="col-xl-4">
                <div class="card dh-card h-100">
                    <div class="card-header dh-card-header">
                        <h5 class="card-title mb-0">
                            <i class="fa fa-bell text-warning me-2"></i>اقدامات در انتظار
                        </h5>
                        <span id="actions-total" class="badge rounded-pill bg-label-secondary">…</span>
                    </div>
                    <div class="card-body pt-0" id="actions-list">
                        @for ($i = 0; $i < 5; $i++)
                            <div class="dh-skeleton-row"><span class="dh-skeleton"></span></div>
                        @endfor
                    </div>
                </div>
            </div>
            <div class="col-xl-8">
                <div class="card dh-card h-100">
                    <div class="card-header dh-card-header flex-wrap gap-2">
                        <div>
                            <h5 class="card-title mb-0">جریان واریز و برداشت</h5>
                            <span class="text-muted small">۱۴ روز اخیر · ارزش دلاری (USDT) · تراکنش‌های موفق کاربران</span>
                        </div>
                        <div id="cashflow-totals" class="dh-stat-strip"></div>
                    </div>
                    <div class="card-body pt-0">
                        <div id="cashflow-chart" class="dh-chart-lg">
                            <span class="dh-skeleton dh-skeleton-block"></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Top pairs + OTC split --}}
        <div class="row g-4 mb-4">
            <div class="col-xl-4 col-md-6">
                <div class="card dh-card h-100">
                    <div class="card-header dh-card-header">
                        <h5 class="card-title mb-0">
                            <i class="fa fa-chart-line text-primary me-2"></i>جفت‌ارزهای پرمعامله Spot
                        </h5>
                        <span class="text-muted small">۷ روز اخیر</span>
                    </div>
                    <div class="card-body pt-0" id="top-spot-pairs">
                        @for ($i = 0; $i < 5; $i++)
                            <div class="dh-skeleton-row"><span class="dh-skeleton"></span></div>
                        @endfor
                    </div>
                </div>
            </div>
            <div class="col-xl-4 col-md-6">
                <div class="card dh-card h-100">
                    <div class="card-header dh-card-header">
                        <h5 class="card-title mb-0">
                            <i class="fa fa-right-left text-success me-2"></i>جفت‌ارزهای پرمعامله OTC
                        </h5>
                        <span class="text-muted small">۷ روز اخیر</span>
                    </div>
                    <div class="card-body pt-0" id="top-otc-pairs">
                        @for ($i = 0; $i < 5; $i++)
                            <div class="dh-skeleton-row"><span class="dh-skeleton"></span></div>
                        @endfor
                    </div>
                </div>
            </div>
            <div class="col-xl-4">
                <div class="card dh-card h-100">
                    <div class="card-header dh-card-header">
                        <h5 class="card-title mb-0">خرید و فروش OTC</h5>
                        <span class="text-muted small">۷ روز اخیر</span>
                    </div>
                    <div class="card-body pt-0" id="otc-split">
                        <span class="dh-skeleton dh-skeleton-block"></span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Financial summary + user assets --}}
        <div class="row g-4">
            <div class="col-xl-7">
                <div class="card dh-card h-100">
                    <div class="card-header dh-card-header flex-wrap gap-2">
                        <h5 class="card-title mb-0">خلاصه مالی صرافی</h5>
                        <div class="btn-group btn-group-sm dh-period" role="group" id="financial-period">
                            <button type="button" class="btn btn-outline-primary" data-period="today">امروز</button>
                            <button type="button" class="btn btn-outline-primary" data-period="7d">۷ روز</button>
                            <button type="button" class="btn btn-outline-primary" data-period="30d">۳۰ روز</button>
                            <button type="button" class="btn btn-outline-primary active" data-period="all">همه</button>
                        </div>
                    </div>
                    <div class="card-body pt-0">
                        <div class="dh-tabs" id="financial-tabs" role="tablist">
                            <button type="button" class="dh-tab active" data-type="withdrawals"><i class="fa fa-arrow-up"></i>برداشت کاربران</button>
                            <button type="button" class="dh-tab" data-type="deposits"><i class="fa fa-arrow-down"></i>واریز کاربران</button>
                            <button type="button" class="dh-tab" data-type="otc_fees"><i class="fa fa-coins"></i>کارمزد OTC</button>
                            <button type="button" class="dh-tab" data-type="spot_fees"><i class="fa fa-chart-line"></i>کارمزد Spot</button>
                            <button type="button" class="dh-tab" data-type="withdrawal_fees"><i class="fa fa-percent"></i>کارمزد برداشت</button>
                            <button type="button" class="dh-tab" data-type="ref_buys"><i class="fa fa-cart-shopping"></i>خرید از صرافی مرجع</button>
                            <button type="button" class="dh-tab" data-type="ref_sells"><i class="fa fa-hand-holding-dollar"></i>فروش در صرافی مرجع</button>
                            <button type="button" class="dh-tab" data-type="ref_withdrawals"><i class="fa fa-right-left"></i>برداشت از صرافی مرجع</button>
                        </div>
                        <div id="financial-content">
                            <span class="dh-skeleton dh-skeleton-block"></span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-xl-5">
                <div class="card dh-card h-100">
                    <div class="card-header dh-card-header">
                        <div>
                            <h5 class="card-title mb-0">دارایی کاربران به تفکیک ارز</h5>
                            <span class="text-muted small">موجودی کیف پول‌ها به ارزش روز</span>
                        </div>
                    </div>
                    <div class="card-body pt-0" id="user-assets">
                        @for ($i = 0; $i < 6; $i++)
                            <div class="dh-skeleton-row"><span class="dh-skeleton"></span></div>
                        @endfor
                    </div>
                </div>
            </div>
        </div>

        {{-- Pending action details --}}
        <div class="modal fade" id="dh-action-modal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dh-action-title"></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
                    </div>
                    <div class="modal-body" id="dh-action-body"></div>
                    <div class="modal-footer">
                        <a href="#" class="btn btn-primary" id="dh-action-all">مشاهده همه در صفحه مربوط</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('vendor-script')
    @vite(['resources/assets/vendor/libs/apex-charts/apexcharts.js', 'resources/assets/js/dashboard-modern.js'])
@endsection

@section('vendor-style')
    @vite(['resources/assets/vendor/libs/apex-charts/apex-charts.scss', 'resources/assets/vendor/libs/dashboard/dashboard-modern.scss'])
@endsection
