<aside id="layout-menu" class="layout-menu menu-vertical menu bg-menu-theme">
    <div class="app-brand demo">
        <a href="" class="app-brand-link layout-menu-toggle" draggable="false">
            <img src="{{ asset('images/logo/logo.svg') }}" class="img-fluid w-50">
        </a>
        <a href="javascript:void(0);" class="layout-menu-toggle menu-link text-large ms-auto">
            {{-- <i class="ti menu-toggle-icon d-none d-xl-block ti-sm align-middle"></i> --}}
            <i class="fa-solid fa-scrubber d-none d-xl-block align-middle "></i>
            {{-- <i class="fa-solid fa-scrubber"></i> --}}
            <i class="fa-light fa-xmark d-block d-xl-none ti-sm align-middle"></i>
        </a>
    </div>

    <div class="menu-inner-shadow"></div>

    <ul class="menu-inner py-1">
        @if (!empty($securityResetLock))
            <li class="menu-header small text-uppercase">
                <span class="menu-header-text">بازنشانی امنیتی</span>
            </li>
            @if (!empty($securityResetPasswordPending))
                <li class="menu-item @if (request()->routeIs('admin.profile.password.*')) active @endif">
                    <a href="{{ route('admin.profile.password.edit') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-lock-alt fa-sm"></i>
                        <div>تغییر گذرواژه</div>
                    </a>
                </li>
            @else
                <li class="menu-item @if (request()->routeIs('admin.profile.2fa.edit')) active @endif">
                    <a href="{{ route('admin.profile.2fa.edit') }}" class="menu-link">
                        <i class="menu-icon fa-brands fa-google fa-sm"></i>
                        <div>فعال‌سازی دوباره 2FA</div>
                    </a>
                </li>
            @endif
        @elseif ($panelLocked)
            <li class="menu-header small text-uppercase">
                <span class="menu-header-text">حساب کاربری</span>
            </li>
            <li class="menu-item @if (request()->routeIs('admin.profile.edit', 'admin.profile.update')) active @endif">
                <a href="{{ route('admin.profile.edit') }}" class="menu-link">
                    <i class="menu-icon fa-light fa-user-alt fa-sm"></i>
                    <div>اطلاعات کاربری</div>
                </a>
            </li>
            <li class="menu-item @if (request()->routeIs('admin.profile.password.*')) active @endif">
                <a href="{{ route('admin.profile.password.edit') }}" class="menu-link">
                    <i class="menu-icon fa-regular fa-lock-alt fa-sm"></i>
                    <div>ویرایش گذرواژه</div>
                </a>
            </li>
            <li class="menu-item @if (request()->routeIs('admin.profile.2fa.edit')) active @endif">
                <a href="{{ route('admin.profile.2fa.edit') }}" class="menu-link">
                    <i class="menu-icon fa-brands fa-google fa-sm"></i>
                    <div>احراز هویت دو مرحله ای</div>
                </a>
            </li>
        @else
            <li class="menu-item @if (request()->is('admin')) active @endif">
                <a href="{{ route('admin.dashboard') }}" class="menu-link">
                    {{-- <i class=" tf-icons ti ti-users"></i> --}}
                    <i class="menu-icon  fa-regular fa-chart-pie-simple fa-sm"></i>
                    <div>داشبورد</div>
                </a>
            </li>
            <li class="menu-item @if (request()->is('admin/financial-dashboard*')) active @endif">
                <a href="{{ route('admin.financial-dashboard') }}" class="menu-link">
                    <i class="menu-icon  fa-regular fa-chart-pie-simple fa-sm"></i>
                    <div>داشبورد مالی</div>
                </a>
            </li>
            @can('accounting.login')
                <li class="menu-item">
                    <a href="{{ route('admin.accounting.sso') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-calculator fa-sm"></i>
                        <div>پنل حسابداری</div>
                    </a>
                </li>
            @endcan
            <li class="menu-header small text-uppercase">
                <span class="menu-header-text">افراد و دپارتمان ها</span>
            </li>
            @can('admin.index')
                <li class="menu-item @if (request()->is('admin/admins')) active @endif">
                    <a href="{{ route('admin.admin.index') }}" class="menu-link">
                        {{-- <i class=" tf-icons ti ti-users"></i> --}}

                        <i class="menu-icon fa-solid fa-user-tie-hair fa-lg"></i>
                        <div>مدیریت همکاران</div>
                    </a>
                </li>
            @endcan

            @can('user.index')
                <li class="menu-item @if (request()->is('admin/users*') && !request()->is('admin/users/financial-status*')) active @endif">
                    <a href="{{ route('admin.user.index') }}" class="menu-link">
                        <i class="menu-icon fa-light fa-users fa-lg"></i>
                        <div>مدیریت کاربران</div>
                    </a>
                </li>
            @endcan
            @can('user.index')
                <li class="menu-item @if (request()->is('admin/users/financial-status*')) active @endif">
                    <a href="{{ route('admin.user.financial-status') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-user-lock fa-lg"></i>
                        <div>کاربران مسدود شده</div>
                    </a>
                </li>
            @endcan
            @can('user.index')
                <li class="menu-item @if (request()->is('admin/locked-balances*')) active @endif">
                    <a href="{{ route('admin.locked-balance.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-lock fa-lg"></i>
                        <div>دارایی مسدود شده</div>
                    </a>
                </li>
            @endcan
            @can('user.inquiry')
                <li class="menu-item @if (request()->is('admin/inquiry*')) active @endif">
                    <a disabled="" href="{{ route('admin.inquiry.index') }}" class="menu-link">
                        <i class="menu-icon fa-light fa-user-alt fa-lg"></i>
                        <div>استعلام کاربر</div>
                    </a>
                </li>
            @endcan


            <li class="menu-header small text-uppercase">
                <span class="menu-header-text">بخش مدیریت فروش</span>
            </li>
            @can('referral_code.index')
                <li class="menu-item @if (request()->is('admin/referral-codes*')) active @endif">
                    <a href="{{ route('admin.referral_code.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-user-tag fa-sm"></i>
                        <div>کدهای معرف</div>
                    </a>
                </li>
            @endcan
            <li class="menu-header small text-uppercase">
                <span class="menu-header-text">مالی و خرید ها</span>
            </li>
            {{-- @can('order.index') --}}
            {{-- <li class="menu-item @if (request()->is('admin/exchange/market123123*')) active @endif"> --}}
            {{-- <a href="{{route('admin.wallet.index')}}" class="menu-link"> --}}
            {{-- <i class="menu-icon fa-regular fa-wallet"></i> --}}
            {{-- <div>مدیریت کیف پول ها</div> --}}
            {{-- </a> --}}
            {{-- </li> --}}
            {{-- @endcan --}}
            @can('transaction')
                <li class="menu-item @if (request()->is('admin/transactions*')) active @endif">
                    <a href="{{ route('admin.transaction.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-chart-candlestick"></i>
                        <div>لیست تراکنش ها</div>
                    </a>
                </li>
            @endcan
            @can('otc_order')
                <li class="menu-item @if (request()->is('admin/otc*')) active @endif">
                    <a href="{{ route('admin.otc_orders.index') }}" class="menu-link">
                        <i class="menu-icon  fa-regular fa-swap"></i>
                        <div>معاملات OTC</div>
                    </a>
                </li>
            @endcan
            @can('spot')
                <li class="menu-item @if (request()->is('admin/spot*')) active open @endif">
                    <a href="javascript:void(0);" class="menu-link menu-toggle">
                        <i class="menu-icon  fa-regular fa-chart-waterfall"></i>
                        <div>مدیریت اسپات</div>
                    </a>
                    <ul class="menu-sub">
                        <li class="menu-item @if (request()->is('admin/spot/orders*')) active @endif">
                            <a href="{{ route('admin.spot_orders.index') }}" class="menu-link">
                                <i class="menu-icon  fa-regular fa-chart-waterfall"></i>
                                <div>سفارشات اسپات</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/spot/trades*')) active @endif">
                            <a href="{{ route('admin.spot_trades.index') }}" class="menu-link">
                                <i class="menu-icon  fa-regular fa-chart-waterfall"></i>
                                <div>معاملات اسپات</div>
                            </a>
                        </li>
                    </ul>
                </li>
            @endcan
            @can('deposit')
                <li class="menu-item @if (request()->is('admin/deposits*')) active @endif">
                    <a href="{{ route('admin.deposit.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-square-arrow-down-left"></i>
                        <div>لیست واریزی ها</div>
                    </a>
                </li>
            @endcan
            @can('withdrawal')
                <li class="menu-item @if (request()->is('admin/withdrawal*')) active @endif">
                    <a href="{{ route('admin.withdrawal.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-square-arrow-up-right"></i>
                        <div>لیست برداشت ها</div>
                    </a>
                </li>
            @endcan
            @can('stock')
                <li class="menu-item @if (request()->is('admin/stock*')) active open @endif">
                    <a href="javascript:void(0);" class="menu-link menu-toggle">
                        <i class="menu-icon  fa-regular fa-chart-waterfall"></i>
                        <div>مدیریت معجزه قرن</div>
                    </a>
                    <ul class="menu-sub">
                        <li class="menu-item @if (request()->is('admin/stocks*')) active @endif">
                            <a href="{{ route('admin.stock.index') }}" class="menu-link">
                                <i class="menu-icon  fa-regular fa-chart-waterfall"></i>
                                <div>مدیریت سهم ها</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/stock-contracts*')) active @endif">
                            <a href="{{ route('admin.stock-contract.index') }}" class="menu-link">
                                <i class="menu-icon fa-regular fa-chart-waterfall"></i>
                                <div>مدیریت قراردادها</div>
                            </a>
                        </li>
                    </ul>
                </li>
            @endcan

            @canany(['currency', 'market', 'ref-exchanges', 'ref-exchanges-spot-orders'])
                <li class="menu-header small text-uppercase">
                    <span class="menu-header-text">مدیریت صرافی</span>
                </li>
                <li class="menu-item @if (request()->is('admin/exchange/currencies*')) active @endif">
                    <a href="{{ route('admin.currency.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-circle-dollar"></i>
                        <div>Currency</div>
                    </a>
                </li>
                <li class="menu-item @if (request()->is('admin/exchange/market*')) active @endif">
                    <a href="{{ route('admin.market.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-shop"></i>
                        <div>Market</div>
                    </a>
                </li>
                <li class="menu-item @if (request()->is('admin/ref-exchange*')) active open @endif">
                    <a href="javascript:void(0);" class="menu-link menu-toggle">
                        <div class="d-inline-flex position-relative">

                            <i class="menu-icon fa-regular fa-display-chart-up-circle-dollar"></i>
                        </div>

                        <div>صرافی های مرجع</div>

                    </a>
                    <ul class="menu-sub">
                        <li class="menu-item @if (request()->is('admin/ref-exchanges') && !request()->is('admin/ref-exchanges/*')) active @endif">
                            <a href="{{ route('admin.exchange.index') }}" class="menu-link">
                                <i class="menu-icon fa-regular fa-display-chart-up-circle-dollar"></i>
                                <div>مدیریت صرافی های مرجع</div>
                            </a>
                        </li>

                        @can('ref-exchanges-spot-orders')
                            <li class="menu-item @if (request()->is('admin/ref-exchanges/spot-orders*')) active @endif">
                                <a href="{{ route('admin.ref-exchange.spot-orders.index') }}" class="menu-link">
                                    <i class="menu-icon fa-regular fa-book-open-cover"></i>
                                    <div>سفارش‌های اسپات صرافی مرجع</div>
                                </a>
                            </li>
                        @endcan
                        <li class="menu-item @if (request()->is('admin/ref-exchanges/wallets/binance*')) active @endif">
                            <a href="{{ route('admin.exchange.wallet', ['exchange' => 'binance']) }}" class="menu-link">
                                <i class="menu-icon fa-light fa-user fa-sm"></i>
                                <div>صرافی مرجع (Binance)</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/ref-exchanges/wallets/coinex*')) active @endif">
                            <a href="{{ route('admin.exchange.wallet', ['exchange' => 'coinex']) }}" class="menu-link">
                                <i class="menu-icon fa-light fa-user fa-sm"></i>
                                <div>صرافی مرجع (Coinex)</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/ref-exchanges/wallets/mexc*')) active @endif">
                            <a href="{{ route('admin.exchange.wallet', ['exchange' => 'mexc']) }}" class="menu-link">
                                <i class="menu-icon fa-light fa-user fa-sm"></i>
                                <div>صرافی مرجع (Mexc)</div>
                            </a>
                        </li>


                    </ul>
                </li>

            @endcanany
            @can(['support'])
                <li class="menu-header small text-uppercase">
                    <span class="menu-header-text">بخش ارتباط با کاربر</span>
                </li>
                <li class="menu-item @if (request()->is('admin/tickets*')) active open @endif">
                    <a href="javascript:void(0);" class="menu-link menu-toggle">
                        <div class="d-inline-flex position-relative">
                            <i class="menu-icon  fa-regular fa-headset "></i>

                            <span class="badge rounded-pill bg-danger badge-dot badge-notifications badge-bling"></span>
                        </div>

                        <div>مدیریت تیکت ها</div>

                    </a>
                    <ul class="menu-sub">
                        <li class="menu-item @if (request()->routeIs('admin.tickets.index') && request('status') === \App\Enums\TicketStatusEnum::OPEN->value) active @endif">
                            <a href="{{ route('admin.tickets.index', ['status' => \App\Enums\TicketStatusEnum::OPEN]) }}"
                                class="menu-link">
                                <i class="menu-icon fa-light fa-user fa-sm"></i>
                                <div>تیکت های جدید</div>
                            </a>
                        </li>

                        <li class="menu-item @if (request()->routeIs('admin.tickets.index') && !request()->has('status')) active @endif">
                            <a href="{{ route('admin.tickets.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-ticket"></i>
                                <div>همه تیکت ها</div>
                            </a>
                        </li>

                        <li class="menu-item @if (request()->routeIs('admin.tickets.index') && request('status') === \App\Enums\TicketStatusEnum::InProgress->value) active @endif">
                            <a href="{{ route('admin.tickets.index', ['status' => \App\Enums\TicketStatusEnum::InProgress]) }}"
                                class="menu-link">
                                <i class="menu-icon fa-light fa-key fa-sm"></i>
                                <div>تیکت های فعال</div>
                            </a>
                        </li>

                        <li class="menu-item @if (request()->routeIs('admin.tickets.index') && request('status') === \App\Enums\TicketStatusEnum::CLOSED->value) active @endif">
                            <a href="{{ route('admin.tickets.index', ['status' => \App\Enums\TicketStatusEnum::CLOSED]) }}"
                                class="menu-link">
                                <i class="menu-icon fa-light fa-key fa-sm"></i>
                                <div>بسته شده</div>
                            </a>
                        </li>
                    </ul>
                </li>
            @endcanany
            @can(['wallet'])
                <li class="menu-header small text-uppercase">
                    <span class="menu-header-text">مدیریت کیف پول‌ها</span>
                </li>

                <li class="menu-item @if (request()->is('admin/exchange/wallets*')) active open @endif">
                    <a href="javascript:void(0);" class="menu-link menu-toggle">
                        <i class="menu-icon fa-regular fa-wallet"></i>
                        <div>کیف پول‌های صرافی</div>
                    </a>
                    <ul class="menu-sub">
                        <li class="menu-item @if (request()->is('admin/exchange/wallets/hotWallets*')) active @endif">
                            <a href="{{ route('admin.exchange.hot-wallet') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-key fa-sm"></i>
                                <div>Hot Wallet</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/exchange/wallets/localWallets')) active @endif">
                            <a href="{{ route('admin.exchange.local-wallet') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-key fa-sm"></i>
                                <div>داخلی</div>
                            </a>
                        </li>

                    </ul>

                </li>
                <li class="menu-item @if (request()->is('admin/ref-exchanges/assets-gathering-to-hd-wallet*')) active open @endif">
                    <a href="javascript:void(0);" class="menu-link menu-toggle">
                        <i class="menu-icon fa-regular fa-wallet"></i>
                        <div>تجمیع دارایی</div>
                    </a>
                    <ul class="menu-sub">
                        <li class="menu-item @if (request()->is('admin/ref-exchanges/assets-gathering-to-hd-wallet')) active @endif">
                            <a href="{{ route('admin.ref-exchange.assets-gathering-to-hd-wallet.index') }}"
                                class="menu-link">
                                <i class="menu-icon fa-regular fa-wallet"></i>
                                <div>سابقه تجمیع HDWallet</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/ref-exchanges/assets-gathering-to-hd-wallet/pending-withdrawal')) active @endif">
                            <a href="{{ route('admin.ref-exchange.assets-gathering-to-hd-wallet.pending-withdrawal') }}"
                                class="menu-link">
                                <i class="menu-icon fa-regular fa-wallet"></i>
                                <div>تجمیع های تکمیل نشده</div>
                            </a>
                        </li>
                    </ul>
                </li>
                @can('hd_wallet')
                    <li class="menu-item @if (request()->is('admin/hd-wallet*')) active open @endif">
                        <a href="javascript:void(0);" class="menu-link menu-toggle">
                            <i class="menu-icon fa-regular fa-wallet"></i>
                            <div>مدیریت HD Wallet</div>
                        </a>
                        <ul class="menu-sub">
                            <li class="menu-item @if (request()->is('admin/hd-wallet/index*')) active @endif">
                                <a href="{{ route('admin.hd-wallet.index') }}" class="menu-link">
                                    <i class="menu-icon fa-regular fa-wallet"></i>
                                    <div>گزارش موجودی HD Wallet</div>
                                </a>
                            </li>
                            <li class="menu-item @if (request()->is('admin/hd-wallet/currencies')) active @endif">
                                <a href="{{ route('admin.hd-wallet.currencies') }}" class="menu-link">
                                    <i class="menu-icon fa-regular fa-wallet"></i>
                                    <div>لیست ارزها</div>
                                </a>
                            </li>
                            @can('import-hd-wallet')
                                <li class="menu-item @if (request()->is('admin/hd-wallet/wallets*')) active @endif">
                                    <a href="{{ route('admin.hd-wallet.wallets') }}" class="menu-link">
                                        <i class="menu-icon fa-regular fa-file-import"></i>
                                        <div>ایمپورت ولت</div>
                                    </a>
                                </li>
                            @endcan
                            <li class="menu-item @if (request()->is('admin/hd-wallet/sweeper-transactions*')) active @endif">
                                <a href="{{ route('admin.hd-wallet.sweeper-transactions') }}" class="menu-link">
                                    <i class="menu-icon fa-regular fa-arrows-rotate"></i>
                                    <div>تراکنش‌های Sweeper</div>
                                </a>
                            </li>

                        </ul>
                    </li>
                @endcan
            @endcanany

            <li class="menu-header small text-uppercase">
                <span class="menu-header-text">مدیریت API</span>
            </li>
            <li class="menu-item @if (request()->is('admin/api-systems*')) active open @endif">
                <a href="javascript:void(0);" class="menu-link menu-toggle">
                    <i class="menu-icon fa-regular fa-code"></i>
                    <div>سیستم‌های API</div>
                </a>
                <ul class="menu-sub">
                    <li class="menu-item @if (request()->is('admin/api-systems') && !request()->is('admin/api-systems/create')) active @endif">
                        <a href="{{ route('admin.api-system.index') }}" class="menu-link">
                            <i class="menu-icon fa-light fa-list fa-sm"></i>
                            <div>لیست سیستم‌ها</div>
                        </a>
                    </li>
                    <li class="menu-item @if (request()->is('admin/api-systems/create')) active @endif">
                        <a href="{{ route('admin.api-system.create') }}" class="menu-link">
                            <i class="menu-icon fa-light fa-plus fa-sm"></i>
                            <div>افزودن سیستم جدید</div>
                        </a>
                    </li>
                    <li class="menu-item @if (request()->is('admin/api-systems/statistics')) active @endif">
                        <a href="{{ route('admin.api-system.statistics') }}" class="menu-link">
                            <i class="menu-icon fa-light fa-chart-bar fa-sm"></i>
                            <div>آمار و گزارشات</div>
                        </a>
                    </li>
                </ul>
            </li>
            @can('bot-management')
                <li class="menu-header small text-uppercase">
                    <span class="menu-header-text">ربات</span>
                </li>

                <li class="menu-item @if (request()->is('admin/auto-trade*')) active open @endif">
                    <a href="javascript:void(0);" class="menu-link menu-toggle">
                        <i class="menu-icon fa-regular fa-head-side-circuit"></i>
                        <div>توسل سیستم</div>
                    </a>
                    <ul class="menu-sub">
                        <li class="menu-item @if (request()->is('admin/auto-trade/settings*')) active @endif">
                            <a href="{{ route('admin.bot.settings.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-sliders fa-sm"></i>
                                <div>تنظیمات کلی</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/auto-trade/signals*')) active @endif">
                            <a href="{{ route('admin.bot.signal.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-signal fa-sm"></i>
                                <div>سیگنال‌ها</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/auto-trade/orders*')) active @endif">
                            <a href="{{ route('admin.bot.order.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-list-check fa-sm"></i>
                                <div>سفارش‌ها</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/auto-trade/currencies*')) active @endif">
                            <a href="{{ route('admin.bot.currency.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-coins fa-sm"></i>
                                <div>لیست ارزها</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/auto-trade/sell-migration*')) active @endif">
                            <a href="{{ route('admin.bot.sell-migration.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-arrow-right-arrow-left fa-sm"></i>
                                <div>انتقال پله‌های فروش</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/auto-trade/waiting-sells*')) active @endif">
                            <a href="{{ route('admin.bot.waiting-sells.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-hourglass-half fa-sm"></i>
                                <div>پله‌های در انتظار ثبت</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/auto-trade/wallet-transfers*')) active @endif">
                            <a href="{{ route('admin.bot.wallet-transfer.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-right-left fa-sm"></i>
                                <div>واریز/برداشت‌ها</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/auto-trade/reports*')) active @endif">
                            <a href="{{ route('admin.bot.report.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-chart-line fa-sm"></i>
                                <div>گزارش‌ها</div>
                            </a>
                        </li>
                        <li class="menu-item @if (request()->is('admin/auto-trade/test-lab*')) active @endif">
                            <a href="{{ route('admin.bot.test-lab.index') }}" class="menu-link">
                                <i class="menu-icon fa-light fa-flask fa-sm"></i>
                                <div>آزمایشگاه تست</div>
                            </a>
                        </li>
                    </ul>
                </li>
                <li class="menu-item  @if (request()->is('admin/bot*')) active @endif">
                    <a href="{{ route('admin.setting.spot-bot.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-robot fa-sm"></i>
                        <div>بات اسپات</div>
                        <span class="badge new-badge ms-auto">New</span>
                    </a>
                </li>
            @endcan


            @can('admin-activity')
                <li class="menu-header small text-uppercase">
                    <span class="menu-header-text">فعالیت ادمین‌ها</span>
                </li>
                <li class="menu-item @if (request()->is('admin/admin-activity*')) active @endif">
                    <a href="{{ route('admin.admin-activity.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-clipboard-list"></i>
                        <div>گزارش اکشن‌ها</div>
                        <span class="badge new-badge ms-auto">New</span>
                    </a>
                </li>
            @endcan

            @canany(['report'])
                <li class="menu-header small text-uppercase">
                    <span class="menu-header-text">گزارشات</span>
                </li>
                <li class="menu-item @if (request()->is('admin/report/deposit*')) active @endif">
                    <a href="{{ route('admin.report.deposit') }}" class="menu-link">
                        <i class="menu-icon fa-solid fa-chart-line-up"></i>
                        <div>گزارش واریز</div>
                    </a>
                </li>
                <li class="menu-item @if (request()->is('admin/report/withdrawal*')) active @endif">
                    <a href="{{ route('admin.report.withdrawal') }}" class="menu-link">
                        <i class="menu-icon fa-solid fa-chart-line-down"></i>

                        <div>گزارش برداشت</div>
                    </a>
                </li>
                <li class="menu-item @if (request()->is('admin/report/user-registration-report*')) active @endif">
                    <a href="{{ route('admin.report.getUserRegistrationState') }}" class="menu-link">
                        <i class="menu-icon fa-solid fa-chart-user"></i>
                        <div>گزارش ثبت نام کاربران</div>
                    </a>
                </li>
                <li class="menu-item @if (request()->is('admin/report/ref-exchange/bought-history*')) active @endif">
                    <a href="{{ route('admin.report.ref-exchange.bought-history') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-display-chart-up-circle-dollar"></i>
                        <div>گزارش خرید از صرافی‌ مرجع</div>
                    </a>
                </li>
            @endcanany

            @can('site-menu')
                <li class="menu-header small text-uppercase">
                    <span class="menu-header-text">سایت</span>
                </li>
                <li class="menu-item @if (request()->is('admin/site-menus*')) active @endif">
                    <a href="{{ route('admin.site-menu.education.edit') }}" class="menu-link">
                        <i class="menu-icon fa-light fa-graduation-cap fa-sm"></i>
                        <div>مدیریت منوی لندینگ</div>
                    </a>
                </li>
            @endcan

            @canany(['setting.int.index', 'setting.ext.index', 'security-settings'])
                <li class="menu-header small text-uppercase">
                    <span class="menu-header-text">مدیریت سیستم</span>
                </li>

                <li class="menu-item @if (request()->is('admin/admins/notification*')) active @endif">
                    <a href="{{ route('admin.admin.notifications.index') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-bell"></i>
                        <div>اعلان های مدیریت</div>
                        @if ($unreadCount > 0)
                            <div class="badge bg-danger rounded-pill ms-auto">{{ $unreadCount }}</div>
                        @endif

                    </a>
                </li>

                @can('roles.permissions')
                    <li class="menu-item @if (request()->is(['admin/roles*', 'admin/permissions*'])) active open @endif">
                        <a href="javascript:void(0);" class="menu-link menu-toggle">
                            <i class="menu-icon fa-regular fa-user-group fa-sm"></i>
                            <div>نقش ها و مجوزها</div>
                        </a>
                        <ul class="menu-sub">
                            <li class="menu-item @if (request()->is('admin/roles*')) active @endif">
                                <a href="{{ route('admin.role.index') }}" class="menu-link">
                                    <i class="menu-icon fa-light fa-user fa-sm"></i>
                                    <div>نقش ها</div>
                                </a>
                            </li>
                            <li class="menu-item @if (request()->is('admin/permissions*')) active @endif">
                                <a href="{{ route('admin.permission.index') }}" class="menu-link">
                                    <i class="menu-icon fa-light fa-key fa-sm"></i>
                                    <div>مجوزها</div>
                                </a>
                            </li>
                        </ul>

                    </li>
                @endcan
                <li class="menu-item @if (request()->is('admin/internal-settings*') ||
                        request()->is('admin/security-settings*') ||
                        request()->is('admin/docker*')) active open @endif">
                    <a href="javascript:void(0);" class="menu-link menu-toggle">
                        <i class="menu-icon fa-regular fa-cog fa-sm"></i>
                        <div> پیکربندی سیستم</div>
                    </a>
                    <ul class="menu-sub">
                        @can('setting.int.index')
                            <li class="menu-item  @if (request()->is('admin/internal-settings*')) active @endif">
                                <a href="{{ route('admin.internal.setting.index') }}" class="menu-link">
                                    <div>تنظیمات داخلی</div>
                                </a>
                            </li>
                            <li class="menu-item  @if (request()->is('admin/docker*')) active @endif">
                                <a href="{{ route('admin.docker.index') }}" class="menu-link">
                                    <div>مدیریت کانتینرهای داکر</div>
                                </a>
                            </li>
                        @endcan
                        @can('security-settings')
                            <li class="menu-item  @if (request()->is('admin/security-settings*')) active @endif">
                                <a href="{{ route('admin.security-settings.index') }}" class="menu-link">
                                    <div>تنظیمات امنیتی</div>
                                </a>
                            </li>
                        @endcan
                        {{-- @can('setting.ext.index') --}}
                        {{-- <li class="menu-item  @if (request()->is('admin/external-settings*')) active @endif"> --}}
                        {{-- <a href="{{route('admin.external-setting.index')}}" disabled="disabled" class="menu-link"> --}}
                        {{-- <div>تنظیمات خارجی</div> --}}
                        {{-- </a> --}}
                        {{-- </li> --}}
                        {{-- @endcan --}}
                    </ul>
                </li>
            @endcan
            @can('viewPulse')
                <li class="menu-item @if (request()->is('pulse*')) active @endif">
                    <a href="{{ url('pulse') }}" class="menu-link">
                        <i class="menu-icon fa-regular fa-monitor-heart-rate fa-sm"></i>
                        <div> عملکرد API (Pulse)</div>
                    </a>
                </li>
            @endcan
            @can('view-logs')
                @if (!app()->environment('production') && Route::has('telescope'))
                    <li class="menu-item @if (request()->route()->getName() == 'telescope') active @endif">
                        <a href="{{ route('telescope') }}" class="menu-link">
                            <i class="menu-icon fa-light fa-telescope fa-sm"></i>
                            <div> تلسکوپ</div>
                        </a>
                    </li>
                @endif

                <li class="menu-item @if (request()->is('/log-viewer*')) active @endif">
                    <a href="{{ url('./log-viewer') }}" class="menu-link">
                        <i class="menu-icon  fa-regular  fa-circle-exclamation fa-sm"></i>
                        <div> Logs and Errors</div>
                    </a>
                </li>
            @endcan

        @endif
    </ul>
</aside>
