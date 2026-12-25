<?php

namespace App\Providers;

use App\Models\Admin;
use App\Models\User;
use App\Repositories\ExchangeRepository;
use App\Repositories\LockedBalanceRepository;
use App\Repositories\WalletRepository;
use App\Repositories\MarketRepository;
use App\Repositories\Interfaces\ExchangeRepositoryInterface;
use App\Repositories\Interfaces\LockedBalanceRepositoryInterface;
use App\Repositories\Interfaces\MarketRepositoryInterface;
use App\Repositories\Interfaces\WalletRepositoryInterface;
use App\Services\Socket\OriginGuardedPusherServer;
use Illuminate\Cache\RedisStore;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Reverb\Protocols\Pusher\Server as PusherServer;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
        $this->app->bind(MarketRepositoryInterface::class, MarketRepository::class);
        $this->app->bind(ExchangeRepositoryInterface::class, ExchangeRepository::class);
        $this->app->bind(WalletRepositoryInterface::class, WalletRepository::class);
        $this->app->bind(LockedBalanceRepositoryInterface::class, LockedBalanceRepository::class);
        $this->app->bind(PusherServer::class, OriginGuardedPusherServer::class);
    }

    public function boot(): void
    {
        // Both apps read and write this store, so a planted entry must never turn into a PHP object.
        Cache::extend('redis_plain', fn ($app, array $config) => Cache::repository(
            (new RedisStore($app['redis'], $config['prefix'], $config['connection'], false))->setLockConnection($config['lock_connection'])
        ));

        if (config('app.env') !== 'local') {
            URL::forceScheme('https');
        }

        // LengthAwarePaginator builds links from request()->url(), which ignores
        // URL::forceScheme and stays http when TLS ends at the proxy. Route the
        // path through the URL generator so pagination hrefs match the page scheme.
        Paginator::currentPathResolver(function () {
            return url(request()->path());
        });
        // Pulse's own gate allows everyone in local; deny by default so only the Spatie permission grants access.
        Gate::define('viewPulse', fn () => false);
        Gate::define('security-settings', fn (Admin $admin) => $admin->hasRole('super_admin'));
        Gate::define('import-hd-wallet', fn (Admin $admin) => $admin->hasRole('super_admin'));
        // Pulse data is recorded by api-service, so its user ids belong to App\Models\User, not Admin.
        Pulse::users(fn ($ids) => User::whereIn('id', $ids)->get()->map(fn (User $user) => [
            'id' => $user->id,
            'name' => $user->fullname(),
            'extra' => $user->email,
        ]));
        //
        Paginator::defaultView('dashboard.layout.vendor.vuexy_pagination');

        View::composer(
            ['dashboard.layout.sidebar', 'dashboard.layout.navbar', 'dashboard.layout.security_banner'],
            function ($view) {
                $admin = Auth::guard('admin')->user();
                $securityResetPasswordPending = (bool) $admin?->securityResetPasswordPending();
                $securityResetTwoFactorPending = (bool) $admin?->securityResetTwoFactorPending();
                $securityResetLock = $securityResetPasswordPending || $securityResetTwoFactorPending;
                $requiresTwoFactor = ! $securityResetLock && (bool) $admin?->mustSetUpTwoFactor();
                $passwordDeadline = $securityResetLock ? null : $admin?->passwordChangeDeadline();
                $passwordOverdue = (bool) $passwordDeadline?->isPast();

                $view->with([
                    'requiresTwoFactor' => $requiresTwoFactor,
                    'passwordDeadline' => $passwordDeadline,
                    'passwordOverdue' => $passwordOverdue,
                    'securityResetPasswordPending' => $securityResetPasswordPending,
                    'securityResetTwoFactorPending' => $securityResetTwoFactorPending,
                    'securityResetLock' => $securityResetLock,
                    // Panel is locked down to the profile pages
                    'panelLocked' => $requiresTwoFactor || $passwordOverdue || $securityResetLock,
                ]);
            }
        );
        View::composer('dashboard.layout.sidebar', function ($view) {
            $admin = Auth::guard('admin')->user();
            $unreadCount = $admin ? $admin->unreadNotifications->count() : 0;
            $view->with('unreadCount', $unreadCount);
        });
        View::composer('dashboard.layout.navbar', function ($view) {
            $admin = auth()->user(); // Get authenticated admin
            $notifications = $admin->unreadNotifications;
            $unreadCount = $admin ? $admin->unreadNotifications->count() : 0;
            $view->with(['unreadCount' => $unreadCount, 'notifications' => $notifications]);
        });
    }
}
