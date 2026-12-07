@php
    use App\Enums\LockedBalanceTypeEnum;
    use App\Helpers\DateFormatter;

    $lockDetails = $wallet->lockedBalanceDetails;
    $recorded = $lockDetails->reduce(function ($carry, $detail) {
        return bcadd($carry, (string) $detail->amount, 8);
    }, '0');
    $lockedAmount = (string) $wallet->locked_balance;
    $balanceAmount = (string) $wallet->balance;
    $hasGap = bccomp($lockedAmount, $recorded, 8) !== 0;
    $share = bccomp($balanceAmount, '0', 8) === 1
        ? min(100, (float) bcmul(bcdiv($lockedAmount, $balanceAmount, 8), '100', 2))
        : 0;
    $reasonCount = $lockDetails->reject(fn ($detail) => $detail->isRelease())->count();
    $currencyName = $wallet->currency?->persian_name ?? $wallet->currency?->name ?? $wallet->currency_symbol;
    $detailsUrl = route('admin.locked-balance.index', [
        'user' => $user->id,
        'currency' => $wallet->currency_symbol,
        'deleted' => '0',
    ]);
@endphp

@once
    <style>
        button.locked-balance-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: .35rem;
            width: auto;
            max-width: 100%;
            margin-top: .35rem;
            padding: .12rem .55rem;
            border: 1px solid #ea5455;
            border-radius: 999px;
            background: transparent;
            color: #ea5455;
            font-size: .78rem;
            font-weight: 500;
            line-height: 1.4;
            white-space: nowrap;
            cursor: pointer;
            direction: ltr;
        }

        button.locked-balance-btn:hover,
        button.locked-balance-btn:focus-visible {
            background: rgba(234, 84, 85, .08);
            color: #ea5455;
            outline: none;
        }

        .locked-reason-modal {
            z-index: 1090;
        }

        .locked-reason-modal .modal-dialog {
            width: min(34rem, calc(100vw - 2rem));
            max-width: 34rem;
            margin-right: auto !important;
            margin-left: auto !important;
        }

        .locked-reason-modal .modal-footer {
            display: flex;
            gap: .5rem;
        }

        .locked-reason-modal .modal-footer .btn {
            flex: 1 1 0;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: .35rem;
            margin: 0;
        }

        .locked-share__track {
            height: .5rem;
            border-radius: 999px;
            background: rgba(40, 199, 111, .25);
            overflow: hidden;
        }

        .locked-share__fill {
            height: 100%;
            border-radius: inherit;
            background: #ea5455;
        }

        .locked-reason-item {
            border: 1px solid rgba(234, 84, 85, .18);
            border-radius: .75rem;
            padding: .85rem 1rem;
            background: rgba(234, 84, 85, .05);
        }

        .locked-reason-item.is-release {
            border-color: rgba(40, 199, 111, .25);
            background: rgba(40, 199, 111, .06);
        }
    </style>
@endonce

<div class="modal fade locked-reason-modal" id="locked-reason-{{ $wallet->id }}" tabindex="-1"
    aria-labelledby="locked-reason-title-{{ $wallet->id }}" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title d-flex align-items-center gap-2" id="locked-reason-title-{{ $wallet->id }}">
                    @if ($wallet->currency)
                        <img src="{{ $wallet->currency->coinLogo() }}" alt="" width="28" height="28"
                            class="rounded-circle">
                    @endif
                    <span>دلیل مسدودی {{ $currencyName }}</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small">
                    این مبلغ کل موجودی مسدود است. هر ردیف یک بخش از همین دارایی است که جداگانه قفل شده.
                </p>
                <div class="row g-2 mb-3">
                    <div class="col-4">
                        <div class="border rounded p-2 text-center h-100">
                            <div class="text-muted small">موجودی کل</div>
                            <div class="fw-bold font-number" dir="ltr">{{ formatNumberTrimZeros($wallet->balance) }}</div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="border rounded p-2 text-center h-100">
                            <div class="text-muted small">در دسترس</div>
                            <div class="fw-bold font-number text-success" dir="ltr">
                                {{ formatNumberTrimZeros(bcsub($balanceAmount, $lockedAmount, 8)) }}
                            </div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="border rounded p-2 text-center h-100">
                            <div class="text-muted small">مسدود</div>
                            <div class="fw-bold font-number text-danger" dir="ltr">{{ formatNumberTrimZeros($lockedAmount) }}</div>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <div class="d-flex justify-content-between small mb-1">
                        <span>{{ formatNumber($share, 1) }}٪ از موجودی این ارز مسدود است</span>
                        <span class="text-muted">{{ $reasonCount }} دلیل مسدودی</span>
                    </div>
                    <div class="locked-share__track">
                        <div class="locked-share__fill" style="width: {{ $share }}%"></div>
                    </div>
                </div>

                @forelse ($lockDetails as $detail)
                    <div class="locked-reason-item {{ $detail->isRelease() ? 'is-release' : '' }} mb-2">
                        <div class="d-flex justify-content-between align-items-start gap-3">
                            <div class="d-flex flex-wrap gap-1">
                                <span class="badge bg-label-{{ $detail->type->color() }}">{{ $detail->type->label() }}</span>
                                @if ($detail->isRelease())
                                    <span class="badge bg-label-success">آزادسازی</span>
                                @endif
                                @if ($detail->type === LockedBalanceTypeEnum::WITHDRAWAL && $detail->withdrawal)
                                    <span class="badge bg-label-{{ $detail->withdrawal->status->color() }}">
                                        {{ $detail->withdrawal->status->label() }}
                                    </span>
                                @endif
                                @if ($detail->type === LockedBalanceTypeEnum::SPOT && $detail->spot)
                                    <span class="badge bg-label-{{ $detail->spot->side->color() }}">{{ $detail->spot->side->label() }}</span>
                                    <span class="badge bg-label-{{ $detail->spot->status->color() }}">{{ $detail->spot->status->label() }}</span>
                                @endif
                            </div>
                            <div class="font-number fw-bold {{ $detail->isRelease() ? 'text-success' : 'text-danger' }}" dir="ltr">
                                {{ formatNumberTrimZeros($detail->amount) }}
                                <small>{{ $wallet->currency_symbol }}</small>
                            </div>
                        </div>
                        <p class="mb-2 mt-2">{{ $detail->reasonText() }}</p>
                        <div class="d-flex flex-wrap justify-content-between gap-2 small text-muted">
                            @if ($detail->getRelatedEntityName())
                                @if ($detail->getRelatedEntityUrl())
                                    <a href="{{ $detail->getRelatedEntityUrl() }}">{{ $detail->getRelatedEntityName() }}</a>
                                @else
                                    <span>{{ $detail->getRelatedEntityName() }}</span>
                                @endif
                            @else
                                <span></span>
                            @endif
                            <span>{{ DateFormatter::convertToPersianDate($detail->created_at, 'H:i %Y/%m/%d') }}</span>
                        </div>
                    </div>
                @empty
                    <div class="alert alert-warning mb-0">
                        <i class="fa-regular fa-triangle-exclamation me-1"></i>
                        مبلغ روی کیف پول مسدود است، ولی هیچ دلیل فعالی برایش ثبت نشده.
                    </div>
                @endforelse

                @if ($lockDetails->isNotEmpty() && $hasGap)
                    <div class="alert alert-warning mt-3 mb-0">
                        <i class="fa-regular fa-triangle-exclamation me-1"></i>
                        جمع ردیف‌های ثبت‌شده
                        <strong class="font-number" dir="ltr">{{ formatNumberTrimZeros($recorded) }}</strong>
                        است، ولی موجودی مسدود کیف پول
                        <strong class="font-number" dir="ltr">{{ formatNumberTrimZeros($lockedAmount) }}</strong>
                        است.
                    </div>
                @endif
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-label-secondary" data-bs-dismiss="modal">بستن</button>
                <a href="{{ $detailsUrl }}" class="btn btn-danger">
                    <i class="fa-regular fa-lock"></i>
                    جزئیات در دارایی مسدود شده
                </a>
            </div>
        </div>
    </div>
</div>
