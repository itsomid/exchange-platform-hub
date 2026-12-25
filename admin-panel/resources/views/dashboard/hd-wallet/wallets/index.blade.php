@extends('dashboard.layout.master')
@section('title', 'ولت‌های HD Wallet')
@section('content')

    <div class="mb-4">
        <h4 class="mb-1">ولت‌های HD Wallet</h4>
        <p class="mb-0 text-muted">اضافه کردن ولت جدید به سرویس ولت. این بخش فقط برای مدیر ارشد قابل مشاهده است.</p>
    </div>

    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0">
                <i class="fa-regular fa-file-import me-2"></i>
                ایمپورت ولت رمزشده
            </h5>
        </div>
        <div class="card-body">
            <div class="alert alert-warning" role="alert">
                فقط متن <strong>رمزشده</strong> را وارد کنید. seed (کلمه‌های بازیابی) را هیچ‌وقت در پنل ننویسید.
            </div>

            <form method="POST" action="{{ route('admin.hd-wallet.wallets.import') }}" autocomplete="off">
                @csrf
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="walletId">شناسهٔ ولت</label>
                        <input type="text" class="form-control font-number @error('wallet_id') is-invalid @enderror" dir="ltr"
                            id="walletId" name="wallet_id" value="{{ old('wallet_id') }}" maxlength="50"
                            pattern="[A-Za-z0-9_\-]+" placeholder="wallet-evm-03" required>
                        <div class="form-text">دقیقاً همان شناسه‌ای که موقع رمز کردن seed وارد کرده‌اید.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="walletName">نام ولت</label>
                        <input type="text" class="form-control @error('name') is-invalid @enderror" id="walletName"
                            name="name" value="{{ old('name') }}" maxlength="100" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="description">توضیحات (اختیاری)</label>
                        <input type="text" class="form-control @error('description') is-invalid @enderror"
                            id="description" name="description" value="{{ old('description') }}" maxlength="500">
                    </div>
                    <div class="col-12">
                        <label class="form-label d-block">شبکه‌ها</label>
                        @foreach ($networks as $network => $label)
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="networks[]"
                                    id="network-{{ $network }}" value="{{ $network }}"
                                    @checked(in_array($network, (array) old('networks', []), true))>
                                <label class="form-check-label" for="network-{{ $network }}">{{ $label }}</label>
                            </div>
                        @endforeach
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="ciphertext">متن رمزشده (Ciphertext)</label>
                        {{-- One line with a pattern: the browser itself stops a seed phrase, which has spaces --}}
                        <input type="text" class="form-control font-number @error('ciphertext') is-invalid @enderror" dir="ltr"
                            id="ciphertext" name="ciphertext" minlength="100" maxlength="10000"
                            pattern="[A-Za-z0-9+\/=._\-]+" spellcheck="false"
                            title="متن رمزشده فاصله ندارد. seed را اینجا وارد نکنید." required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="code">کد دو مرحله‌ای خودتان</label>
                        <input type="text" class="form-control font-number @error('code') is-invalid @enderror" dir="ltr"
                            id="code" name="code" inputmode="numeric" maxlength="6" autocomplete="one-time-code"
                            required>
                        <div class="form-text">هر کد فقط یک بار کار می‌کند.</div>
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary">ایمپورت ولت</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h5 class="card-title mb-0">
                <i class="fa-regular fa-wallet me-2"></i>
                ولت‌های موجود
            </h5>
        </div>
        @if ($wallets === null)
            <div class="card-body text-danger">سرویس ولت جواب نداد و لیست گرفته نشد.</div>
        @else
            <div class="table-responsive text-nowrap">
                <table class="table table-striped">
                    <thead>
                        <tr>
                            <th>شناسه</th>
                            <th>نام</th>
                            <th>توضیحات</th>
                            <th>شبکه‌ها</th>
                            <th>وضعیت</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($wallets as $wallet)
                            <tr>
                                <td><span class="font-number" dir="ltr">{{ $wallet['walletId'] ?? '-' }}</span></td>
                                <td>{{ $wallet['name'] ?? '-' }}</td>
                                <td class="text-wrap">{{ ($wallet['description'] ?? '') ?: '-' }}</td>
                                <td class="text-wrap">
                                    @foreach ($wallet['supportedNetworks'] ?? [] as $network)
                                        <span class="badge bg-label-info">{{ $networks[$network] ?? $network }}</span>
                                    @endforeach
                                </td>
                                <td>
                                    @if (($wallet['status'] ?? null) === 'active')
                                        <span class="badge bg-label-success">فعال</span>
                                    @else
                                        <span class="badge bg-label-secondary">{{ $wallet['status'] ?? '-' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="text-center text-muted">هنوز ولتی اضافه نشده است.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
