@extends('dashboard.layout.master')
@section('title', 'مدیریت معاملات Spot')
@section('content')
    {{--    TODO: Complete OTC ORder Card --}}
    <div class="row g-4 mb-4">
        <div class="col-sm-12 col-xl-3">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex align-items-start justify-content-between">
                        <div class="content-left"><span>تعداد معاملات اسپات</span>
                            <div class="d-flex align-items-center my-1">
                                <h4 class="mb-0 me-2">{{ $spotTrades->total() }}</h4>
                            </div>
                        </div>
                        <span class="badge bg-label-success rounded p-2">
                            <i class="fa-light fa-swap fa-lg"></i>
                        </span>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <div class="card">
        <div class="card-body">
            <div class="card-title header-elements">
                <h5 class="m-0 me-2">فیلتر پیشرفته معاملات اسپات</h5>
                <div class="card-title-elements ms-auto">
                    <button type="button" class="btn btn-sm btn-outline-primary" id="toggleAdvancedFilter">
                        <i class="fas fa-chevron-down me-1"></i>
                        نمایش فیلترهای پیشرفته
                    </button>
                </div>
            </div>
            <form action="{{ route('admin.spot_trades.index') }}" method="get" id="filterForm">
                <!-- Basic Filters Row -->
                <div class="row mb-3">
                    <div class="col-lg-3 col-md-4 col-sm-6 mb-2">
                        <label class="form-label" for="market">بازار:</label>
                        <select name="market" class="form-select" id="market">
                            <option value="">همه بازارها</option>
                            @foreach ($markets as $market)
                                <option value="{{ $market->id }}"
                                    {{ request()->input('market') == $market->id ? 'selected' : '' }}>
                                    {{ $market->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-lg-3 col-md-4 col-sm-6 mb-2">
                        <label class="form-label" for="user">کاربر:</label>
                        <x-user-selection-component input-name="user" multiple="0"
                            selected="{{ request()->filled('user') ? request()->input('user') : '' }}"
                            selected-label="{{ request()->filled('user')
                                ? '(#' .
                                        request()->input('user') .
                                        ') ' .
                                        \App\Models\User::find(request()->input('user'))?->fullname() .
                                        ' - ' .
                                        \App\Models\User::find(request()->input('user'))?->email ??
                                    'کاربر #' . request()->input('user')
                                : '' }}"></x-user-selection-component>
                    </div>
                    <div class="col-lg-2 col-md-4 col-sm-6 mb-2">
                        <label class="form-label" for="date_from">از تاریخ:</label>
                        <input type="text" name="date_from" class="form-control" id="date_from" data-jdp
                            value="{{ request()->input('date_from') }}">
                    </div>
                    <div class="col-lg-2 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="date_to">تا تاریخ:</label>
                        <input type="text" name="date_to" class="form-control" id="date_to" data-jdp
                            value="{{ request()->input('date_to') }}">
                    </div>
                    <div class="col-lg-2 col-md-6 col-12 mb-2">
                        <label class="form-label d-none d-lg-block">&nbsp;</label>
                        <div class="d-flex flex-wrap gap-1 justify-content-start">
                            <button class="btn btn-success btn-sm flex-fill" type="submit" style="min-width: 70px;">
                                <i class="fas fa-search me-1"></i>جستجو
                            </button>
                            <button class="btn btn-outline-secondary btn-sm flex-fill" type="button" id="clearFilters"
                                style="min-width: 70px;">
                                <i class="fas fa-times me-1"></i>پاک کردن
                            </button>
                            <button class="btn btn-outline-info btn-sm flex-fill" type="button" id="exportFiltered"
                                style="min-width: 60px;">
                                <i class="fas fa-download me-1"></i>اکسل
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Advanced Filters Row (Initially Hidden) -->
                <div class="row mb-3" id="advancedFilters" style="display: none;">

                    <div class="col-lg-3 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="quantity_min">حداقل مقدار:</label>
                        <input type="number" name="quantity_min" class="form-control" id="quantity_min" placeholder="0.00"
                            step="0.00000001" value="{{ request()->input('quantity_min') }}">
                    </div>
                    <div class="col-lg-3 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="quantity_max">حداکثر مقدار:</label>
                        <input type="number" name="quantity_max" class="form-control" id="quantity_max" placeholder="0.00"
                            step="0.00000001" value="{{ request()->input('quantity_max') }}">
                    </div>
                    <div class="col-lg-3 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="trade_value_min">حداقل ارزش معامله:</label>
                        <div class="input-group">
                            <input type="number" name="trade_value_min" class="form-control" id="trade_value_min"
                                placeholder="0.00" step="0.01" value="{{ request()->input('trade_value_min') }}">
                            <span class="input-group-text">USDT</span>
                        </div>
                    </div>
                    <div class="col-lg-3 col-md-6 col-sm-6 mb-2">
                        <label class="form-label" for="trade_value_max">حداکثر ارزش معامله:</label>
                        <div class="input-group">
                            <input type="number" name="trade_value_max" class="form-control" id="trade_value_max"
                                placeholder="0.00" step="0.01" value="{{ request()->input('trade_value_max') }}">
                            <span class="input-group-text">USDT</span>
                        </div>
                    </div>
                </div>

                <!-- Filter Summary (Show active filters) -->
                @if (request()->hasAny([
                        'market',
                        'user',
                        'date_from',
                        'date_to',
                        'price_min',
                        'price_max',
                        'quantity_min',
                        'quantity_max',
                        'trade_value_min',
                        'trade_value_max',
                        'ref_exchange_status',
                    ]))
                    <div class="row">
                        <div class="col-12">
                            <div class="alert alert-info d-flex align-items-center">
                                <i class="fas fa-info-circle me-2"></i>
                                <span class="me-2">فیلترهای فعال:</span>
                                <div class="d-flex flex-wrap gap-1">
                                    @if (request()->filled('market'))
                                        @php $selectedMarket = $markets->find(request()->input('market')) @endphp
                                        <span class="badge bg-primary">بازار:
                                            {{ $selectedMarket?->name ?? request()->input('market') }}</span>
                                    @endif
                                    @if (request()->filled('user'))
                                        @php
                                            $selectedUser = \App\Models\User::find(request()->input('user'));
                                        @endphp
                                        @if ($selectedUser)
                                            <span class="badge bg-primary">کاربر: (#{{ $selectedUser->id }})
                                                {{ $selectedUser->fullname() }} - {{ $selectedUser->email }}</span>
                                        @else
                                            <span class="badge bg-primary">کاربر: #{{ request()->input('user') }}</span>
                                        @endif
                                    @endif
                                    @if (request()->filled('date_from'))
                                        <span class="badge bg-primary">از: {{ request()->input('date_from') }}</span>
                                    @endif
                                    @if (request()->filled('date_to'))
                                        <span class="badge bg-primary">تا: {{ request()->input('date_to') }}</span>
                                    @endif
                                    @if (request()->filled('price_min'))
                                        <span class="badge bg-success">قیمت ≥ {{ request()->input('price_min') }}</span>
                                    @endif
                                    @if (request()->filled('price_max'))
                                        <span class="badge bg-success">قیمت ≤ {{ request()->input('price_max') }}</span>
                                    @endif
                                    @if (request()->filled('quantity_min'))
                                        <span class="badge bg-warning">مقدار ≥
                                            {{ request()->input('quantity_min') }}</span>
                                    @endif
                                    @if (request()->filled('quantity_max'))
                                        <span class="badge bg-warning">مقدار ≤
                                            {{ request()->input('quantity_max') }}</span>
                                    @endif
                                    @if (request()->filled('trade_value_min'))
                                        <span class="badge bg-info">ارزش ≥
                                            {{ request()->input('trade_value_min') }}</span>
                                    @endif
                                    @if (request()->filled('trade_value_max'))
                                        <span class="badge bg-info">ارزش ≤
                                            {{ request()->input('trade_value_max') }}</span>
                                    @endif
                                    @if (request()->filled('ref_exchange_status'))
                                        <span class="badge bg-warning">صرافی مرجع:
                                            {{ collect(explode(',', request()->input('ref_exchange_status')))->map(fn ($s) => \App\Enums\RefExchangeSellStatusEnum::tryFrom(trim($s))?->label() ?? $s)->join('، ') }}</span>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @endif
            </form>
        </div>
    </div>

    <div class="card mt-3">
        <div class="card-header">
            <div class="card-title header-elements">
                <h5 class="m-0 me-2">لیست معاملات اسپات</h5>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-striped">
                <thead>
                    <tr>
                        <th class="text-nowrap">
                            @php
                                $currentParams = request()->except([
                                    'sortById',
                                    'sortByQuantity',
                                    'sortByTradeValue',
                                    'sortByCreatedAt',
                                ]);

                                $currentSortDirection = request()->input('sortById', 'desc');
                                $newSortDirection = $currentSortDirection === 'asc' ? 'desc' : 'asc';
                            @endphp
                            <a href="{{ route('admin.spot_trades.index', array_merge($currentParams, ['sortById' => $newSortDirection])) }}"
                                class="text-black">
                                ID
                                @if ($currentSortDirection === 'asc')
                                    <span><i class="fa-solid fa-arrow-up"></i></span>
                                @else
                                    <span><i class="fa-solid fa-arrow-down"></i></span>
                                @endif
                            </a>
                        </th>
                        <th class="text-nowrap">بازار</th>
                        <th class="text-nowrap">
                            @php
                                $currentParams = request()->except([
                                    'sortById',
                                    'sortByQuantity',
                                    'sortByTradeValue',
                                    'sortByCreatedAt',
                                ]);
                                $currentSortDirection = request()->input('sortByQuantity', 'desc');
                                $newSortDirection = $currentSortDirection === 'asc' ? 'desc' : 'asc';
                            @endphp
                            <a href="{{ route('admin.spot_trades.index', array_merge($currentParams, ['sortByQuantity' => $newSortDirection])) }}"
                                class="text-black">
                                مقدار
                                @if ($currentSortDirection === 'asc')
                                    <span><i class="fa-solid fa-arrow-up"></i></span>
                                @else
                                    <span><i class="fa-solid fa-arrow-down"></i></span>
                                @endif
                            </a>
                        </th>
                        <th class="text-nowrap">
                            @php
                                $currentParams = request()->except([
                                    'sortById',
                                    'sortByQuantity',
                                    'sortByTradeValue',
                                    'sortByCreatedAt',
                                ]);
                                $currentSortDirection = request()->input('sortByTradeValue', 'desc');
                                $newSortDirection = $currentSortDirection === 'asc' ? 'desc' : 'asc';
                            @endphp
                            <a href="{{ route('admin.spot_trades.index', array_merge($currentParams, ['sortByTradeValue' => $newSortDirection])) }}"
                                class="text-black">
                                ارزش معامله (USDT)
                                @if ($currentSortDirection === 'asc')
                                    <span><i class="fa-solid fa-arrow-up"></i></span>
                                @else
                                    <span><i class="fa-solid fa-arrow-down"></i></span>
                                @endif
                            </a>
                        </th>
                        <th class="text-nowrap">کاربر Maker</th>
                        <th class="text-nowrap">کاربر Taker</th>
                        <th class="text-nowrap">کارمزد کل
                            <i class="fa-regular fa-info-circle" data-bs-toggle="tooltip" data-bs-placement="top"
                                data-bs-custom-class="tooltip-dark" title="مجموع ارزش کارمزد maker و taker"></i>
                        </th>
                        <th class="text-nowrap">
                            @php
                                $currentParams = request()->except([
                                    'sortById',
                                    'sortByQuantity',
                                    'sortByTradeValue',
                                    'sortByCreatedAt',
                                ]);
                                $currentSortDirection = request()->input('sortByCreatedAt', 'desc');
                                $newSortDirection = $currentSortDirection === 'asc' ? 'desc' : 'asc';
                            @endphp
                            <a href="{{ route('admin.spot_trades.index', array_merge($currentParams, ['sortByCreatedAt' => $newSortDirection])) }}"
                                class="text-black">
                                تاریخ
                                @if ($currentSortDirection === 'asc')
                                    <span><i class="fa-solid fa-arrow-up"></i></span>
                                @else
                                    <span><i class="fa-solid fa-arrow-down"></i></span>
                                @endif
                            </a>
                        </th>
                        <th class="text-nowrap">وضعیت سفارش
                            <i class="fa-regular fa-info-circle" data-bs-toggle="tooltip" data-bs-placement="top"
                                data-bs-custom-class="tooltip-dark" title="بر اساس وضعیت سفارش maker"></i>
                        </th>
                        <th class="text-nowrap">جزییات</th>
                    </tr>
                </thead>
                <tbody class="table-border-bottom-0">
                    @if ($spotTrades->isEmpty())
                        <tr>
                            <td colspan="14" class="text-center">تراکنشی یافت نشد.</td>
                        </tr>
                    @else
                        @foreach ($spotTrades as $spotTrade)
                            @php
                                $hedgeSide = $spotTrade->refExchangeHedgeSide();
                                $hedgeLabel = $hedgeSide === 'buy' ? 'خرید' : 'فروش';
                                $refExchangeName = $spotTrade->refExchangeDisplayName($activeRefExchange?->name);
                                $refTx = $spotTrade->refExchangeTransaction;
                                $refFilledValue = $refTx?->response_data['filled_value'] ?? null;
                                $refCompletedAt = $refTx?->completedAt();
                                $refAdminName = trim((string) ($refTx?->admin?->fullname() ?? ''));
                                $refCompletedLate = $refCompletedAt
                                    && $spotTrade->created_at
                                    && ($refCompletedAt->getTimestamp() - $spotTrade->created_at->getTimestamp()) > 180;
                                $refWasManual = $refAdminName !== ''
                                    || in_array((int) $spotTrade->id, $manualRefTradeIds ?? [], true)
                                    || $refCompletedLate;
                            @endphp
                            <tr class="table-striped">
                                <td>{{ $spotTrade->id }}</td>
                                <td class="text-heading fw-medium">
                                    <img src="{{ asset($spotTrade->market->baseCurrency->coinLogo()) }}"
                                        class="rounded-circle" width="32px">
                                    <small class="ms-1">{{ $spotTrade->market->name }}</small>
                                </td>
                                <td>
                                    <span class="ms-1">{{ formatNumberTrimZeros($spotTrade->quantity) }}</span>
                                    <small>{{ $spotTrade->market->base_currency }}</small>
                                </td>
                                <td dir="ltr">{{ formatNumberTrimZeros($spotTrade->price * $spotTrade->quantity) }}
                                    <small>USDT</small>
                                </td>
                                <td>{{ $spotTrade->makerOrder->user->email }}
                                    <div class="mt-1">
                                        سمت: <span
                                            class="badge bg-{{ $spotTrade->makerSide === 'BUY' ? 'success' : 'danger' }}">
                                            {{ $spotTrade->makerSide }} </span>
                                    </div>

                                </td>
                                <td>{{ $spotTrade->takerOrder->user->email }}
                                    <div class="mt-1">
                                        سمت: <span
                                            class="badge bg-{{ $spotTrade->takerSide === 'BUY' ? 'success' : 'danger' }}">
                                            {{ $spotTrade->takerSide }} </span>
                                    </div>
                                </td>
                                <td class="text-info" dir="ltr">
                                    {{ formatNumberTrimZeros($spotTrade->total_commission_value) }}
                                    <small>USDT</small>
                                </td>
                                <td dir="ltr">
                                    {{ \App\Helpers\DateFormatter::convertToPersianDate($spotTrade->created_at, '%Y/%m/%d H:i:s') }}<br>
                                    <small
                                        class="badge bg-label-secondary">{{ $spotTrade->created_at->format('Y/m/d') }}</small>
                                </td>
                                <td>
                                    <span class="badge bg-label-{{ $spotTrade->makerOrder->status->color() }}">
                                        {{ $spotTrade->makerOrder->status->label() }}
                                    </span>
                                    @if (
                                        $spotTrade->ref_exchange_sell_status &&
                                            $spotTrade->ref_exchange_sell_status !== \App\Enums\RefExchangeSellStatusEnum::NOT_REQUIRED)
                                        <br>
                                        <small
                                            class="badge bg-label-{{ $spotTrade->ref_exchange_sell_status->color() }} mt-1">
                                            {{ $refExchangeName ?: 'صرافی مرجع' }}: {{ $spotTrade->ref_exchange_sell_status->label() }}
                                        </small>
                                        <br>
                                        <small class="text-muted">{{ $hedgeLabel }} مارکت</small>
                                    @endif
                                </td>
                                <td>
                                    <a href="" class="btn btn-sm btn-icon" data-bs-toggle="modal"
                                        data-bs-target="#trade-{{ $spotTrade->id }}">
                                        <i class="fa-light fa-eye fa-lg"></i>
                                    </a>
                                    @if (auth()->user()->hasRole('tech_developers'))
                                        <button type="button" class="btn btn-sm btn-icon btn-text-warning"
                                            data-bs-toggle="modal" data-bs-target="#note-trade-{{ $spotTrade->id }}"
                                            title="ثبت نوت">
                                            <i
                                                class="{{ $spotTrade->notes ? 'fa-solid' : 'fa-regular' }} fa-note-sticky fa-lg {{ $spotTrade->notes ? 'text-warning' : '' }}"></i>
                                        </button>
                                    @endif

                                    {{-- Manual reference-exchange hedge. Buy when the bot sold, otherwise sell. --}}
                                    @if ($spotTrade->ref_exchange_sell_status === \App\Enums\RefExchangeSellStatusEnum::PENDING)
                                        <button type="button"
                                            class="btn btn-icon btn-text-warning trigger-ref-exchange-sell"
                                            data-trade-id="{{ $spotTrade->id }}"
                                            data-hedge-side="{{ $hedgeSide }}"
                                            data-bs-toggle="tooltip"
                                            title="تکمیل {{ $hedgeLabel }} در صرافی مرجع">
                                            <i class="fa-solid fa-arrow-right-arrow-left"></i>
                                        </button>
                                    @endif

                                    {{-- Reset Failed Status Button --}}
                                    @if ($spotTrade->ref_exchange_sell_status === \App\Enums\RefExchangeSellStatusEnum::FAILED)
                                        <button type="button"
                                            class="btn btn-icon btn-text-danger reset-ref-exchange-sell"
                                            data-trade-id="{{ $spotTrade->id }}"
                                            data-hedge-side="{{ $hedgeSide }}"
                                            data-bs-toggle="tooltip"
                                            title="ریست و تلاش مجدد {{ $hedgeLabel }}">
                                            <i class="fa-solid fa-rotate-right fa-lg"></i>
                                        </button>
                                    @endif
                                    <div class="modal fade " id="trade-{{ $spotTrade->id }}" tabindex="-1"
                                        aria-modal="true" role="dialog">
                                        <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
                                            <div class="modal-content spot-trade-detail">
                                                <div class="modal-header">
                                                    <div class="d-flex align-items-center gap-3 flex-grow-1">
                                                        <img src="{{ asset($spotTrade->market->baseCurrency->coinLogo()) }}"
                                                            class="rounded-circle spot-trade-detail__logo"
                                                            alt="{{ $spotTrade->market->base_currency }}">
                                                        <div>
                                                            <div class="d-flex align-items-center flex-wrap gap-2">
                                                                <h5 class="mb-0">{{ $spotTrade->market->name }}</h5>
                                                                <span class="badge bg-label-primary">{{ $spotTrade->takerOrder->type->label() }}</span>
                                                            </div>
                                                            <div class="text-muted small mt-1">
                                                                جزئیات معامله
                                                                <span class="font-number" dir="ltr">#{{ $spotTrade->id }}</span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"
                                                        aria-label="Close"></button>
                                                </div>
                                                <div class="modal-body">
                                                    <div class="row g-3 mb-3">
                                                        <div class="col-md-6">
                                                            <div class="spot-trade-detail__card">
                                                                <div class="d-flex align-items-center justify-content-between mb-2">
                                                                    <span class="spot-trade-detail__label">Maker</span>
                                                                    <span class="badge bg-label-{{ $spotTrade->makerSide === 'BUY' ? 'success' : 'danger' }}">
                                                                        {{ $spotTrade->makerSide }}
                                                                    </span>
                                                                </div>
                                                                <div class="fw-medium text-break" dir="ltr">{{ $spotTrade->makerOrder->user->email }}</div>
                                                                <div class="text-muted small text-break" dir="ltr">{{ $spotTrade->makerOrder->user->username }}</div>
                                                                <div class="mt-2">
                                                                    <span class="spot-trade-detail__label">شماره سفارش</span>
                                                                    <div class="spot-trade-detail__order-id font-number" dir="ltr">#{{ $spotTrade->maker_order_id }}</div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="col-md-6">
                                                            <div class="spot-trade-detail__card">
                                                                <div class="d-flex align-items-center justify-content-between mb-2">
                                                                    <span class="spot-trade-detail__label">Taker</span>
                                                                    <span class="badge bg-label-{{ $spotTrade->takerSide === 'BUY' ? 'success' : 'danger' }}">
                                                                        {{ $spotTrade->takerSide }}
                                                                    </span>
                                                                </div>
                                                                <div class="fw-medium text-break" dir="ltr">{{ $spotTrade->takerOrder->user->email }}</div>
                                                                <div class="text-muted small text-break" dir="ltr">{{ $spotTrade->takerOrder->user->username }}</div>
                                                                <div class="mt-2">
                                                                    <span class="spot-trade-detail__label">شماره سفارش</span>
                                                                    <div class="spot-trade-detail__order-id font-number" dir="ltr">#{{ $spotTrade->taker_order_id }}</div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    <div class="row g-3 mb-3">
                                                        <div class="col-6 col-lg-3">
                                                            <div class="spot-trade-detail__card">
                                                                <span class="spot-trade-detail__label">سهم از سفارش Maker</span>
                                                                <div class="spot-trade-detail__value font-number" dir="ltr">
                                                                    {{ formatNumber(($spotTrade->quantity / $spotTrade->makerOrder->quantity) * 100) }}%
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="col-6 col-lg-3">
                                                            <div class="spot-trade-detail__card">
                                                                <span class="spot-trade-detail__label">مقدار</span>
                                                                <div class="spot-trade-detail__value font-number" dir="ltr">
                                                                    {{ formatNumberTrimZeros($spotTrade->quantity) }}
                                                                    <small class="text-muted">{{ $spotTrade->market->base_currency }}</small>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="col-6 col-lg-3">
                                                            <div class="spot-trade-detail__card">
                                                                <span class="spot-trade-detail__label">قیمت</span>
                                                                <div class="spot-trade-detail__value font-number" dir="ltr">
                                                                    {{ formatNumberTrimZeros($spotTrade->price) }}
                                                                    <small class="text-muted">{{ $spotTrade->market->quote_currency }}</small>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="col-6 col-lg-3">
                                                            <div class="spot-trade-detail__card">
                                                                <span class="spot-trade-detail__label">ارزش</span>
                                                                <div class="spot-trade-detail__value font-number" dir="ltr">
                                                                    {{ formatNumberTrimZeros($spotTrade->price * $spotTrade->quantity) }}
                                                                    <small class="text-muted">{{ $spotTrade->market->quote_currency }}</small>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    <div class="row g-3 mb-4">
                                                        <div class="col-md-4">
                                                            <div class="spot-trade-detail__card">
                                                                <span class="spot-trade-detail__label">کارمزد Maker</span>
                                                                <div class="spot-trade-detail__value font-number" dir="ltr">
                                                                    {{ formatNumberTrimZeros($spotTrade->commission->maker_commission_amount) }}
                                                                    <small class="text-muted">{{ $spotTrade->commission->maker_commission_currency }}</small>
                                                                </div>
                                                                <div class="text-muted small font-number mt-1" dir="ltr">
                                                                    {{ formatNumberTrimZeros($spotTrade->maker_commission_value) }} USDT
                                                                    · {{ formatNumberTrimZeros($spotTrade->commission->maker_commission_percentage) }}%
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <div class="spot-trade-detail__card">
                                                                <span class="spot-trade-detail__label">کارمزد Taker</span>
                                                                <div class="spot-trade-detail__value font-number" dir="ltr">
                                                                    {{ formatNumberTrimZeros($spotTrade->commission->taker_commission_amount) }}
                                                                    <small class="text-muted">{{ $spotTrade->commission->taker_commission_currency }}</small>
                                                                </div>
                                                                <div class="text-muted small font-number mt-1" dir="ltr">
                                                                    {{ formatNumberTrimZeros($spotTrade->taker_commission_value) }} USDT
                                                                    · {{ formatNumberTrimZeros($spotTrade->commission->taker_commission_percentage) }}%
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <div class="spot-trade-detail__card">
                                                                <span class="spot-trade-detail__label">مجموع کارمزد</span>
                                                                <div class="spot-trade-detail__value text-info font-number" dir="ltr">
                                                                    {{ formatNumberTrimZeros($spotTrade->total_commission_value) }}
                                                                    <small>USDT</small>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    @if (
                                                        $spotTrade->ref_exchange_sell_status &&
                                                            $spotTrade->ref_exchange_sell_status !== \App\Enums\RefExchangeSellStatusEnum::NOT_REQUIRED)
                                                        <div class="spot-trade-detail__ref">
                                                            <div class="d-flex align-items-start justify-content-between gap-3 mb-3">
                                                                <div>
                                                                    <h6 class="mb-1">
                                                                        اطلاعات سفارش در
                                                                        <span class="spot-trade-detail__exchange" dir="ltr">{{ $refExchangeName ?: 'صرافی مرجع' }}</span>
                                                                    </h6>
                                                                    @if ($refTx?->market)
                                                                        <div class="text-muted small font-number" dir="ltr">{{ $refTx->market }}</div>
                                                                    @endif
                                                                </div>
                                                                <div class="d-flex flex-wrap justify-content-end gap-2">
                                                                    <span class="badge bg-label-secondary" dir="ltr">MARKET</span>
                                                                    <span class="badge bg-label-{{ $hedgeSide === 'buy' ? 'success' : 'danger' }}" dir="ltr">{{ strtoupper($hedgeSide) }}</span>
                                                                    <span class="badge bg-label-{{ $spotTrade->ref_exchange_sell_status->color() }}">
                                                                        {{ $spotTrade->ref_exchange_sell_status->label() }}
                                                                    </span>
                                                                </div>
                                                            </div>

                                                            @if ($refTx)
                                                                <div class="spot-trade-detail__ref-id mb-3">
                                                                    <span class="spot-trade-detail__label">شناسه سفارش</span>
                                                                    <div class="spot-trade-detail__order-id font-number" dir="ltr">#{{ $refTx->order_id }}</div>
                                                                </div>
                                                                <div class="row g-3">
                                                                    <div class="col-6 col-lg-3">
                                                                        <span class="spot-trade-detail__label">سمت ثبت‌شده</span>
                                                                        <div class="fw-medium">{{ $refTx->side === 'buy' ? 'خرید' : 'فروش' }}</div>
                                                                    </div>
                                                                    <div class="col-6 col-lg-3">
                                                                        <span class="spot-trade-detail__label">مقدار مچ‌شده</span>
                                                                        <div class="fw-medium font-number" dir="ltr">
                                                                            {{ formatNumberTrimZeros($spotTrade->quantity) }}
                                                                            <small class="text-muted">{{ $spotTrade->market->base_currency }}</small>
                                                                        </div>
                                                                    </div>
                                                                    <div class="col-6 col-lg-3">
                                                                        <span class="spot-trade-detail__label">مقدار پر شده</span>
                                                                        <div class="fw-medium font-number" dir="ltr">
                                                                            {{ formatNumberTrimZeros($refTx->filled_amount) }}
                                                                            <small class="text-muted">{{ $refTx->currency_symbol }}</small>
                                                                        </div>
                                                                    </div>
                                                                    <div class="col-6 col-lg-3">
                                                                        <span class="spot-trade-detail__label">مبلغ پر شده</span>
                                                                        <div class="fw-medium font-number" dir="ltr">
                                                                            @if ($refFilledValue !== null && $refFilledValue !== '')
                                                                                {{ formatNumberTrimZeros($refFilledValue) }}
                                                                                <small class="text-muted">{{ $spotTrade->market->quote_currency }}</small>
                                                                            @else
                                                                                —
                                                                            @endif
                                                                        </div>
                                                                    </div>
                                                                    <div class="col-6 col-lg-3">
                                                                        <span class="spot-trade-detail__label">کارمزد صرافی</span>
                                                                        <div class="fw-medium font-number" dir="ltr">{{ formatNumberTrimZeros($refTx->fee ?? 0) }}</div>
                                                                    </div>
                                                                    <div class="col-6 col-lg-3">
                                                                        <span class="spot-trade-detail__label">زمان تکمیل</span>
                                                                        @if ($refCompletedAt)
                                                                            <div class="fw-medium">{{ \App\Helpers\DateFormatter::convertToPersianDate($refCompletedAt, '%Y/%m/%d H:i:s') }}</div>
                                                                            <div class="text-muted small font-number" dir="ltr">{{ $refCompletedAt->format('Y/m/d H:i:s') }}</div>
                                                                        @else
                                                                            <div class="fw-medium">—</div>
                                                                        @endif
                                                                    </div>
                                                                    <div class="col-6 col-lg-3">
                                                                        <span class="spot-trade-detail__label">انجام‌دهنده</span>
                                                                        <div class="fw-medium">
                                                                            @if ($refAdminName !== '')
                                                                                <span class="badge bg-label-warning">دستی</span>
                                                                                {{ $refAdminName }}
                                                                            @elseif ($refWasManual)
                                                                                <span class="badge bg-label-warning">دستی</span>
                                                                                <span class="text-muted">نام ادمین ثبت نشده</span>
                                                                            @else
                                                                                <span class="badge bg-label-secondary">خودکار</span>
                                                                            @endif
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            @else
                                                                <p class="text-muted mb-0">سفارش هنوز در صرافی مرجع ثبت نشده است.</p>
                                                            @endif
                                                        </div>
                                                    @endif
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-label-secondary"
                                                        data-bs-dismiss="modal">بستن</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    @if (auth()->user()->hasRole('tech_developers'))
                                        {{-- Notes Modal --}}
                                        <div class="modal fade" id="note-trade-{{ $spotTrade->id }}" tabindex="-1"
                                            aria-modal="true" role="dialog">
                                            <div class="modal-dialog" role="document">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title">نوت معامله #{{ $spotTrade->id }}</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"
                                                            aria-label="Close"></button>
                                                    </div>
                                                    <div class="modal-body">
                                                        <textarea class="form-control spot-trade-notes-input" rows="5" placeholder="نوت خود را اینجا بنویسید..."
                                                            data-id="{{ $spotTrade->id }}" data-url="{{ route('admin.spot_trades.notes.update', $spotTrade->id) }}">{{ $spotTrade->notes }}</textarea>
                                                    </div>
                                                    <div class="modal-footer">
                                                        <button type="button" class="btn btn-label-secondary"
                                                            data-bs-dismiss="modal">انصراف</button>
                                                        <button type="button"
                                                            class="btn btn-primary save-spot-trade-note"
                                                            data-id="{{ $spotTrade->id }}">ذخیره</button>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @endif
                </tbody>
            </table>
        </div>
        <div class="row mt-4">
            <div class="col-md-12">
                {{ $spotTrades->appends(request()->all())->links() }}
            </div>
        </div>
    </div>

@endsection

@section('vendor-script')
    @vite(['resources/assets/js/jalalidatepicker.js', 'resources/assets/js/forms-extras.js'])
    @vite(['resources/assets/vendor/libs/sweetalert2/sweetalert2.js'])
    <script>
        $(document).ready(function() {
            $('[data-bs-toggle="tooltip"]').tooltip();

            // Advanced Filter Toggle
            $('#toggleAdvancedFilter').click(function() {
                const advancedFilters = $('#advancedFilters, #tradeValueFilters');
                const button = $(this);
                const icon = button.find('i');

                if (advancedFilters.is(':visible')) {
                    advancedFilters.slideUp();
                    icon.removeClass('fa-chevron-up').addClass('fa-chevron-down');
                    button.find('span').text('نمایش فیلترهای پیشرفته');
                } else {
                    advancedFilters.slideDown();
                    icon.removeClass('fa-chevron-down').addClass('fa-chevron-up');
                    button.find('span').text('مخفی کردن فیلترهای پیشرفته');
                }
            });

            // Clear Filters
            $('#clearFilters').click(function() {
                // Clear all form inputs
                $('#filterForm')[0].reset();

                // Clear select2 if used
                $('#filterForm select').val('').trigger('change');

                // Redirect to clean URL
                window.location.href = '{{ route('admin.spot_trades.index') }}';
            });

            // Export Filtered Data
            $('#exportFiltered').click(function() {
                // Create a temporary form for POST request
                const form = $('<form>', {
                    'method': 'POST',
                    'action': '{{ route('admin.spot_trade.excel-export') }}',
                    'target': '_blank'
                });

                // Add CSRF token
                form.append($('<input>', {
                    'type': 'hidden',
                    'name': '_token',
                    'value': '{{ csrf_token() }}'
                }));

                // Add all current filter values
                $('#filterForm').find('input, select').each(function() {
                    const input = $(this);
                    if (input.val() && input.attr('name')) {
                        form.append($('<input>', {
                            'type': 'hidden',
                            'name': input.attr('name'),
                            'value': input.val()
                        }));
                    }
                });

                // Submit the form
                form.appendTo('body').submit().remove();
            });

            // Auto-show advanced filters if any advanced filter is active
            @if (request()->hasAny(['price_min', 'price_max', 'quantity_min', 'quantity_max', 'trade_value_min', 'trade_value_max']))
                $('#toggleAdvancedFilter').click();
            @endif

            // Trigger Reference Exchange Sell
            $(document).on('click', '.trigger-ref-exchange-sell', function() {
                const button = $(this);
                const tradeId = button.data('trade-id');
                const actionLabel = button.data('hedge-side') === 'buy' ? 'خرید' : 'فروش';

                Swal.fire({
                    title: 'تکمیل ' + actionLabel + ' در صرافی مرجع',
                    text: 'آیا از تکمیل ' + actionLabel + ' در صرافی مرجع اطمینان دارید؟',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#696cff',
                    cancelButtonColor: '#8592a3',
                    confirmButtonText: 'بله، انجام بده',
                    cancelButtonText: 'انصراف',
                    customClass: {
                        confirmButton: 'btn btn-primary me-2',
                        cancelButton: 'btn btn-label-secondary'
                    },
                    buttonsStyling: false
                }).then((result) => {
                    if (result.isConfirmed) {
                        button.prop('disabled', true);
                        button.find('i').removeClass('fa-arrow-right-arrow-left').addClass(
                            'fa-spinner fa-spin');

                        $.ajax({
                            url: '{{ route('admin.spot_trades.index') }}/' + tradeId +
                                '/trigger-ref-exchange-sell',
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': '{{ csrf_token() }}'
                            },
                            success: function(response) {
                                if (response.success) {
                                    Swal.fire({
                                        title: 'موفق!',
                                        text: response.message,
                                        icon: 'success',
                                        confirmButtonText: 'باشه',
                                        confirmButtonColor: '#696cff',
                                        customClass: {
                                            confirmButton: 'btn btn-primary'
                                        },
                                        buttonsStyling: false
                                    }).then(() => {
                                        location.reload();
                                    });
                                } else {
                                    Swal.fire({
                                        title: 'خطا!',
                                        text: response.message ||
                                            'خطا در تکمیل سفارش صرافی مرجع',
                                        icon: 'error',
                                        confirmButtonText: 'باشه',
                                        confirmButtonColor: '#696cff',
                                        customClass: {
                                            confirmButton: 'btn btn-primary'
                                        },
                                        buttonsStyling: false
                                    }).then(() => {
                                        location.reload();
                                    });
                                }
                            },
                            error: function(xhr) {
                                const msg = xhr.responseJSON?.message ||
                                    'خطا در ارتباط با سرور';
                                Swal.fire({
                                    title: 'خطا!',
                                    text: msg,
                                    icon: 'error',
                                    confirmButtonText: 'باشه',
                                    confirmButtonColor: '#696cff',
                                    customClass: {
                                        confirmButton: 'btn btn-primary'
                                    },
                                    buttonsStyling: false
                                });
                                button.prop('disabled', false);
                                button.find('i').removeClass('fa-spinner fa-spin')
                                    .addClass('fa-arrow-right-arrow-left');
                            }
                        });
                    }
                });
            });

            // Reset Failed Ref Exchange Sell Status
            $(document).on('click', '.reset-ref-exchange-sell', function() {
                const button = $(this);
                const tradeId = button.data('trade-id');
                const actionLabel = button.data('hedge-side') === 'buy' ? 'خرید' : 'فروش';

                Swal.fire({
                    title: 'ریست وضعیت ' + actionLabel,
                    text: 'وضعیت به "در انتظار" تغییر می‌یابد و می‌توانید مجدداً تلاش کنید.',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: '#696cff',
                    cancelButtonColor: '#8592a3',
                    confirmButtonText: 'بله، ریست کن',
                    cancelButtonText: 'انصراف',
                    customClass: {
                        confirmButton: 'btn btn-primary me-2',
                        cancelButton: 'btn btn-label-secondary'
                    },
                    buttonsStyling: false
                }).then((result) => {
                    if (result.isConfirmed) {
                        $.ajax({
                            url: '{{ route('admin.spot_trades.index') }}/' + tradeId +
                                '/reset-ref-exchange-sell',
                            method: 'POST',
                            headers: {
                                'X-CSRF-TOKEN': '{{ csrf_token() }}'
                            },
                            success: function(response) {
                                Toastify({
                                    text: response.message,
                                    duration: 3000,
                                    gravity: 'top',
                                    position: 'right',
                                    style: {
                                        background: '#28C76F'
                                    }
                                }).showToast();
                                location.reload();
                            },
                            error: function(xhr) {
                                Toastify({
                                    text: xhr.responseJSON?.message ||
                                        'خطا در ریست وضعیت',
                                    duration: 5000,
                                    gravity: 'top',
                                    position: 'right',
                                    style: {
                                        background: '#EA5455'
                                    }
                                }).showToast();
                            }
                        });
                    }
                });
            });

            // Save spot trade note
            $(document).on('click', '.save-spot-trade-note', function() {
                const id = $(this).data('id');
                const textarea = $('.spot-trade-notes-input[data-id="' + id + '"]');
                const url = textarea.data('url');
                const notes = textarea.val();
                const btn = $(this);

                btn.prop('disabled', true);
                $.ajax({
                    url: url,
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    data: {
                        notes: notes
                    },
                    success: function(res) {
                        Toastify({
                            text: res.message,
                            duration: 3000,
                            gravity: 'top',
                            position: 'right',
                            style: {
                                background: '#28C76F'
                            }
                        }).showToast();
                        $('#note-trade-' + id).modal('hide');
                        // Update icon color
                        const noteBtn = $('[data-bs-target="#note-trade-' + id + '"] i');
                        if (notes.trim()) {
                            noteBtn.addClass('text-warning fa-solid').removeClass('fa-regular');
                        } else {
                            noteBtn.removeClass('text-warning fa-solid').addClass('fa-regular');
                        }
                    },
                    error: function() {
                        Toastify({
                            text: 'خطا در ذخیره نوت',
                            duration: 5000,
                            gravity: 'top',
                            position: 'right',
                            style: {
                                background: '#EA5455'
                            }
                        }).showToast();
                    },
                    complete: function() {
                        btn.prop('disabled', false);
                    }
                });
            });
        });
    </script>

    <style>
        .spot-trade-detail .modal-header {
            align-items: flex-start;
        }

        .spot-trade-detail__logo {
            width: 42px;
            height: 42px;
            object-fit: cover;
        }

        .spot-trade-detail__card,
        .spot-trade-detail__ref {
            height: 100%;
            padding: 0.9rem 1rem;
            border: 1px solid var(--bs-border-color);
            border-radius: 0.5rem;
            background: var(--bs-body-bg);
        }

        .spot-trade-detail__ref {
            background: rgba(105, 108, 255, 0.05);
            border-color: rgba(105, 108, 255, 0.22);
        }

        .spot-trade-detail__label {
            display: block;
            margin-bottom: 0.2rem;
            color: var(--bs-secondary-color);
            font-size: 0.75rem;
        }

        .spot-trade-detail [dir="ltr"] {
            direction: ltr;
            text-align: right;
        }

        .spot-trade-detail__value,
        .spot-trade-detail__order-id {
            display: block;
            font-weight: 600;
            line-height: 1.4;
        }

        .spot-trade-detail__ref-id .spot-trade-detail__order-id {
            font-size: 1.25rem;
        }

        .spot-trade-detail__exchange {
            font-weight: 800;
            font-size: 1.05rem;
            color: var(--bs-heading-color);
        }

        /* Custom responsive improvements */
        @media (max-width: 768px) {
            .btn-sm {
                font-size: 0.75rem;
                padding: 0.25rem 0.5rem;
            }

            .table-responsive {
                font-size: 0.85rem;
            }

            .form-label {
                font-size: 0.875rem;
                margin-bottom: 0.25rem;
            }

            .card-header h5 {
                font-size: 1rem;
            }
        }

        @media (max-width: 576px) {
            .btn-sm {
                font-size: 0.7rem;
                padding: 0.2rem 0.4rem;
            }

            .table-responsive {
                font-size: 0.8rem;
            }

            .form-control,
            .form-select {
                font-size: 0.875rem;
            }
        }
    </style>
@endsection
