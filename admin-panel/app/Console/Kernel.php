<?php

namespace App\Console;

use App\Jobs\SyncSweeperTransactionsJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // $schedule->command('inspire')->hourly();
        $schedule->command('fetch:market-history')->everyFiveMinutes();
        $schedule->command('exchange:fetch-min-otc-amount')->dailyAt('01:00');
        $schedule->command('exchange:fetch-deposit-withdrawal-config')->dailyAt('02:00');
        $schedule->command('bitexroom:transfer-to-hot-wallet')->everyFiveMinutes();
        
        // Cleanup incomplete bot orders every 5 minutes
        $schedule->command('orders:cleanup-bot-orders --silent')->everyTenMinutes();

        // Once a day. Not dailyAt(): the admin-cron container sleeps 60 seconds between runs, so it
        // drifts and can skip that one minute.
        $schedule->job(new SyncSweeperTransactionsJob)->everyMinute()->between('03:00', '04:00')
            ->when(fn () => Cache::add('sweeper_transactions_daily_sync', true, now()->addHours(12)));
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');

        require base_path('routes/console.php');
    }
}
