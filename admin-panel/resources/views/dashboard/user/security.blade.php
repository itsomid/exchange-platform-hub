@extends('dashboard.user.layout.master')
@section('title', 'ویرایش رمز عبور')
@section('user-body')

    <!-- Two-steps verification -->
    <div class="card mb-6">
        <div class="card-header">
            <h5 class="mb-6"><i class="fa fa-firewall"></i>
                تنظیمات امنیتی کاربر
            </h5>
        </div>
        <div class="card-body d-flex">

            <a href="{{ route('admin.user.reset-password-email', ['user' => $user->id]) }}" class="btn btn-primary me-3">
                ارسال لینک بازیابی رمز عبور
            </a>

            <form action="{{ route('admin.users.disable-user-two-factor', ['user' => $user->id]) }}" method="post">
                @csrf
                <button class="btn btn-warning" @if (!$user->twoFAStatus()) disabled @endif>
                    غیرفعال سازی ورود دومرحله ایی
                    @if (!$user->twoFAStatus())
                        <small class="mx-2">(ورود دو مرحله ایی غیرفعال است)</small>
                    @endif

                </button>
            </form>

        </div>
    </div>

    <!-- User Recent Devices -->
    <div class="card mb-6">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0">
                <i class="fas fa-shield-alt me-2"></i>
                دستگاه‌های اخیر کاربر
            </h5>
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-label-primary">{{ $tokens->total() }} دستگاه</span>
                <form method="POST"
                    action="{{ route('admin.user.sessions.destroy-all', ['user' => $user->id]) }}"
                    onsubmit="return confirm('همه نشست‌های این کاربر باطل شود؟ تا ورود دوباره به هیچ بخشی از سامانه دسترسی نخواهد داشت.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-danger" @disabled($tokens->total() === 0)>
                        ابطال همه نشست‌ها
                    </button>
                </form>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead class="table-light">
                    <tr>
                        <th class="text-center">وضعیت</th>
                        <th>مرورگر</th>
                        <th>نوع دستگاه</th>
                        <th>مکان</th>
                        <th>نام نشست</th>
                        <th>آدرس IP</th>
                        <th>تاریخ‌ها</th>
                        <th class="text-end">عملیات</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($tokens as $token)
                        <tr>
                            <td class="text-center">
                                @if ($token->is_active)
                                    <span class="badge rounded-pill bg-success">
                                        <i class="fas fa-check"></i>
                                    </span>
                                @else
                                    <span class="badge rounded-pill bg-danger">
                                        <i class="fas fa-times"></i>
                                    </span>
                                @endif
                            </td>
                            <td>
                                <div class="d-flex align-items-center">
                                    <div class="avatar avatar-sm me-3">
                                        <span class="avatar-initial rounded bg-label-secondary">
                                            <i class="fa-brands <x-os-fa-icon :platform="$token->platform_name"></x-os-fa-icon>"></i>
                                        </span>
                                    </div>
                                    <div>
                                        <h6 class="mb-0 text-sm">{{ $token->browser_name }}</h6>
                                        <small class="text-muted">{{ $token->platform_name }} {{ $token->platform_version }}</small>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <span class="badge bg-label-info">
                                    <i class="fas fa-{{ $token->device_type === 'دسکتاپ' ? 'desktop' : ($token->device_type === 'تبلت' ? 'tablet' : 'mobile') }} me-1"></i>
                                    {{ $token->device_type }}
                                </span>
                                @if ($token->device_model)
                                    <br><small class="text-muted">{{ $token->device_model }}</small>
                                @endif
                            </td>
                            <td>
                                <div class="d-flex">
                                    @if ($token->location_country_code)
                                        <span class="fi fi-{{ $token->location_country_code }}" style="font-size: 1rem; margin-left: 8px;"></span>
                                    @endif
                                    <div>
                                        <div class="fw-semibold">{{ $token->location_country }}</div>
                                        <small class="text-muted">{{ $token->location_city }}</small>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <span class="badge bg-label-primary">{{ $token->name }}</span>
                            </td>
                            <td>
                                <code class="text-primary">{{ $token->ip ?? 'N/A' }}</code>
                            </td>
                            <td>
                                <div>
                                    <div class="mb-1 d-flex align-items-center">
                                        <small class="text-muted d-block">
                                            <i class="fas fa-clock ms-1"></i> آخرین فعالیت:
                                        </small>
                                        <span class="text-sm ms-1">{{ \App\Helpers\DateFormatter::convertToPersianDate($token->last_used_at, 'H:i %Y/%m/%d') }}</span>
                                    </div>
                                    <div class="mb-1 d-flex align-items-center">
                                        <small class="text-muted d-block">
                                            <i class="fas fa-calendar-plus ms-1"></i> تاریخ ایجاد:
                                        </small>
                                        <span class="text-sm ms-1">{{ \App\Helpers\DateFormatter::convertToPersianDate($token->created_at, '%Y/%m/%d') }}</span>
                                    </div>
                                    @if ($token->expires_at)
                                        <div class="d-flex align-items-center">
                                            <small class="text-muted d-block">
                                                <i class="fas fa-calendar-times ms-1"></i> تاریخ انقضا:
                                            </small>
                                            <span class="badge bg-label-{{ $token->is_active ? 'success' : 'danger' }} ms-1">{{ \App\Helpers\DateFormatter::convertToPersianDate($token->expires_at, '%Y/%m/%d') }}</span>
                                        </div>
                                    @endif
                                </div>
                            </td>
                            <td class="text-end">
                                @if ($token->is_active)
                                    <form method="POST"
                                        action="{{ route('admin.user.sessions.destroy', ['user' => $user->id, 'session' => $token->id]) }}"
                                        onsubmit="return confirm('این نشست باطل شود؟ کاربر روی این دستگاه باید دوباره وارد شود.');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger">ابطال</button>
                                    </form>
                                @else
                                    <span class="badge bg-label-secondary">منقضی</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    
    {{ $tokens->appends(request()->all())->links() }}

@endsection
@section('vendor-style')
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/gh/lipis/flag-icons@7.0.0/css/flag-icons.min.css">
@endsection
