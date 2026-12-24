<?php

namespace App\Providers;

use App\Listeners\PrepareMailDelivery;
use App\Mail\EmailVerificationMail;
use App\Mail\LoggingMailManager;
use App\Models\SpotOrder;
use App\Models\User;
use App\Services\Bot\ReferenceExchange\BinanceBotAdapter;
use App\Services\Bot\ReferenceExchange\ExchangeContract;
use App\Services\Bot\ReferenceExchange\FakeBotExchange;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RedisStore;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Pulse\Facades\Pulse;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // api-service only records Pulse data; the dashboard is served by admin-panel (shared DB).
        Pulse::ignoreRoutes();

        $this->app->extend('mail.manager', fn ($manager, $app) => new LoggingMailManager($app));

        $this->app->bind(ExchangeContract::class, function () {
            if (config('smart-bot.exchange_driver') === 'fake') {
                return new FakeBotExchange();
            }

            return new BinanceBotAdapter();
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Both apps read and write this store, so a planted entry must never turn into a PHP object.
        Cache::extend('redis_plain', fn ($app, array $config) => Cache::repository(
            (new RedisStore($app['redis'], $config['prefix'], $config['connection'], false))->setLockConnection($config['lock_connection'])
        ));

        $this->loadMigrationsFrom(getcwd().'/../admin-panel/database/migrations');

        Event::listen(MessageSending::class, PrepareMailDelivery::class);

        VerifyEmail::toMailUsing(function (User $notifiable, string $url) {
            $url = $notifiable->getUrlForEmailVerification(); // overwrite url

            return new EmailVerificationMail($notifiable, $url);
        });

        //Spot Order Update
        Gate::define('update-spot-order', function (User $user, SpotOrder $order) {
            return $user->id === $order->user_id;
        });
    }
}
