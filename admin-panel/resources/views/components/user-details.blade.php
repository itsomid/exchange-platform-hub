<div class="card mb-6">
    <div class="card-body pt-12">
        <div class="user-avatar-section">
            <div class=" d-flex align-items-center flex-column">
                <img class="img-fluid rounded mb-4" src="{{ asset('images/avatars/avatar.webp') }}" height="120"
                    width="120" alt="User avatar" />
                <div class="user-info text-center w-100">
                    <h5 class="mb-3">{{ $user->fullname() }}</h5>

                    <div class="d-flex gap-2 justify-content-center">
                        <a href="{{ route('admin.user.edit', $user->id) }}" class="btn btn-icon btn-primary"
                            data-bs-toggle="tooltip" title="مدیریت پروفایل" aria-label="مدیریت پروفایل">
                            <i class="fa-regular fa-user-pen fa-lg"></i>
                        </a>
                        <a href="{{ route('admin.user.security', $user->id) }}" class="btn btn-icon btn-label-primary"
                            data-bs-toggle="tooltip" title="امنیت حساب" aria-label="امنیت حساب">
                            <i class="fa-regular fa-shield-halved fa-lg"></i>
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <h5 class="pb-4 border-bottom mb-4">جزئیات</h5>
        <div class="info-container">
            <ul class="list-unstyled mb-6">
                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">شناسه کاربری:</span>
                    <span class="font-number">#{{ $user->id }}</span>
                </li>
                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">نام کاربری:</span>
                    <span>{{ $user->username }}</span>
                </li>

                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">ایمیل:</span>
                    <span>{{ $user->email }}</span>
                </li>
                <li class="mt-2 d-flex justify-content-between ali">
                    <span class="h6">وضعیت پنل کاربری:</span>
                    <span
                        class="badge bg-label-{{ $user->status->color() }} align-self-baseline">{{ $user->status->label() }}</span>
                </li>
                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">شماره تماس:</span>
                    <span>{{ $user->mobile }}</span>
                </li>
                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">معرف:</span>
                    @if ($user->introducerReferral)
                        <a class="btn btn-primary font-number p-1" data-bs-html='true' data-bs-toggle="tooltip"
                            data-bs-placement="top" data-bs-custom-class="tooltip-dark"
                            title="<span class='fw-medium'>نام:</span>
                                                    {{ $user->introducerReferral->user->fullname() }}</span>
                                                    <br> <span class='fw-medium'>شناسه کاربری:</span>
                                                    <span class='fw-medium font-monospace'>({{ $user->introducerReferral->user->id }}#)</span>">
                            <span>{{ $user->introducerReferral?->user->username }}</span>
                        </a>
                    @else
                        <span>بدون معرف</span>
                    @endif

                </li>
                <li class="mt-3 d-flex justify-content-between">
                    <span class="h6">محدودیت‌های حساب:</span>

                    @php
                        $hasFinancialBlocks = $user->activeFinancialBlocks->isNotEmpty();
                        $emailUnverified = is_null($user->email_verified_at);
                    @endphp

                    @if (!$hasFinancialBlocks && !$emailUnverified)
                        <span class="badge bg-label-success align-self-baseline">بدون محدودیت</span>
                    @else
                        <div class="text-end">
                            @if ($emailUnverified)
                                <span class="badge bg-label-warning ms-1 align-self-baseline">ایمیل تایید نشده</span>
                            @endif
                            @foreach ($user->activeFinancialBlocks as $block)
                                <span
                                    class="badge bg-label-danger ms-1 align-self-baseline">{{ $block->action->label() }}</span>
                            @endforeach
                        </div>
                    @endif
                </li>
                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">احراز هویت دو مرحله ای:</span>
                    <span
                        class="badge bg-label-{{ $user->twoFAStatus() ? 'success' : 'danger' }} align-self-baseline">{{ $user->twoFAStatus() ? 'فعال' : 'غیرفعال' }}</span>
                </li>
                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">تاریخ ایجاد حساب:</span>
                    <span>{{ \App\Helpers\DateFormatter::convertToPersianDate($user->created_at, '%d %B %Y - H:i:s') }}</span>

                </li>
                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">آخرین فعالیت:</span>
                    @if ($user->latestActiveToken)
                        {{ \App\Helpers\DateFormatter::convertToPersianDate($user->latestActiveToken->last_used_at, 'H:i:s %Y/%m/%d') }}
                    @else
                        <span>بدون فعالیت</span>
                    @endif
                </li>
                <li class="mt-2 d-flex justify-content-between">
                    <span class="h6">مکان:</span>
                    @if ($user->latestActiveToken)
                        @php
                            $locationData = $user->latestActiveToken->ip
                                ? App\Helpers\LocationFinder::getLocationData($user->latestActiveToken->ip)
                                : ['country' => 'نامشخص', 'city' => '-', 'country_code' => ''];
                        @endphp
                        <div class="d-flex align-items-center">

                            <div class="text-end">
                                <div class="fw-semibold">
                                    @if ($locationData['country_code'])
                                        <span class="fi fi-{{ $locationData['country_code'] }}"
                                            style="font-size: 0.8rem; margin-left: 8px;"></span>
                                    @endif{{ $locationData['country'] }}
                                </div>
                                <small class="text-muted">{{ $locationData['city'] }}</small>
                                <br>
                                <code class="text-primary"
                                    style="font-size: 0.75rem;">{{ $user->latestActiveToken->ip }}</code>
                            </div>
                        </div>
                    @else
                        <span>بدون فعالیت</span>
                    @endif
                </li>


            </ul>
            <div class="d-flex flex-column flex-md-row align-items-stretch gap-2">
                @if ($user->status === \App\Enums\UserStatusEnum::INACTIVE)
                    <form class="m-0" style="flex:1 1 0;min-width:0" action="{{ route('admin.user.active-user', $user->id) }}" method="POST">
                        @csrf
                        @method('PATCH')
                        <button class="btn btn-success w-100 h-100" style="white-space:normal;line-height:1.35"
                            onclick="return confirm('آیا از فعال سازی کاربر مطمئن هستید؟')">
                            فعالسازی کاربر
                        </button>
                    </form>
                @else
                    <form class="m-0" style="flex:1 1 0;min-width:0" action="{{ route('admin.user.toggle-status', $user->id) }}" method="POST">
                        @csrf
                        @method('PATCH')
                        <button
                            class="btn btn-{{ $user->status === \App\Enums\UserStatusEnum::SUSPEND ? 'success' : 'danger' }} w-100 h-100"
                            style="white-space:normal;line-height:1.35"
                            onclick="return confirm('آیا مطمئن هستید؟')">
                            {{ $user->status === \App\Enums\UserStatusEnum::SUSPEND ? 'فعالسازی کاربر' : 'تعلیق کاربر' }}
                        </button>
                    </form>
                    @if ($emailUnverified)
                        <form class="m-0" style="flex:1 1 0;min-width:0" action="{{ route('admin.user.verify-email', $user->id) }}" method="POST">
                            @csrf
                            @method('PATCH')
                            <button type="submit" class="btn btn-warning w-100 h-100" style="white-space:normal;line-height:1.35"
                                onclick="return confirm('آیا از تایید ایمیل این کاربر مطمئن هستید؟')">
                                تایید ایمیل
                            </button>
                        </form>
                    @endif
                @endif
                <button type="button" class="btn btn-outline-danger" style="flex:1 1 0;min-width:0;white-space:normal;line-height:1.35"
                    data-bs-toggle="modal" data-bs-target="#forceLogoutModal-{{ $user->id }}">
                    خروج کاربر از پنل
                </button>
            </div>
            @if ($user->status === \App\Enums\UserStatusEnum::INACTIVE)
                <p class="mt-2 mb-0 text-danger text-center">کاربر ایمیل خود را تایید نکرده است</p>
            @endif
        </div>
    </div>
</div>

<div class="modal fade" id="forceLogoutModal-{{ $user->id }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">خروج کاربر {{ $user->fullname() }} از پنل کاربریش</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="بستن"></button>
            </div>
            <div class="modal-body">
                <p class="mb-3">
                    تا وقتی توکن‌های این کاربر حذف نشوند، بستن صفحه برای او کافی نیست و همچنان می‌تواند
                    بدون ورود دوباره از دستگاه‌های قبلی وارد شود.
                </p>
                <div class="alert alert-warning mb-0" role="alert">
                    مدیریت نشست‌ها هر دستگاه را جدا نشان می‌دهد. خروج از تمام دستگاه‌ها همهٔ توکن‌های
                    همین کاربر را همین حالا حذف می‌کند و او باید دوباره وارد شود.
                </div>
            </div>
            <div class="modal-footer">
                <a href="{{ route('admin.user.security', $user->id) }}" class="btn btn-primary">
                    <i class="fa-regular fa-shield-halved me-1"></i>
                    مدیریت نشست‌ها
                </a>
                <form action="{{ route('admin.user.sessions.destroy-all', $user->id) }}" method="POST">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-danger">
                        <i class="fa-solid fa-right-from-bracket me-1"></i>
                        خروج از تمام دستگاه‌ها
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>


@section('vendor-style')
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/lipis/flag-icons@7.0.0/css/flag-icons.min.css">
@endsection

@section('vendor-script')
    <script>
        $(document).ready(function() {
            $('[data-bs-toggle="tooltip"]').tooltip();
        });
    </script>
@endsection
