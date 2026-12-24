<?php

namespace App\Providers;

use App\Models\Admin;
use Illuminate\Support\Facades\Gate;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeApplicationServiceProvider;

class TelescopeServiceProvider extends TelescopeApplicationServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Telescope::night();

        $this->hideSensitiveRequestDetails();

        Telescope::filter(function (IncomingEntry $entry) {
            if ($this->app->environment('local')) {
                return true;
            }

            return $entry->isReportableException() ||
                   $entry->isFailedRequest() ||
                   $entry->isFailedJob() ||
                   $entry->isScheduledTask() ||
                   $entry->hasMonitoredTag();
        });
    }

    /**
     * Prevent sensitive request details from being logged by Telescope.
     */
    protected function hideSensitiveRequestDetails(): void
    {
        Telescope::hideRequestParameters(['_token']);

        Telescope::hideRequestHeaders([
            'cookie',
            'x-csrf-token',
            'x-xsrf-token',
            'set-cookie',
            'x-api-key',
            'apikey',
            'x-internal-token',
            'tron-pro-api-key',
            'x-mexc-apikey',
            'x-mbx-apikey',
            'x-coinex-key',
            'x-coinex-sign',
        ]);
    }

    /**
     * Telescope opens for everyone when APP_ENV is "local"; always require the gate instead.
     */
    protected function authorization()
    {
        $this->gate();

        Telescope::auth(fn () => Gate::check('viewTelescope'));
    }

    /**
     * Register the Telescope gate.
     *
     * This gate determines who can access Telescope in every environment.
     */
    protected function gate(): void
    {
        Gate::define('viewTelescope', function (Admin $admin) {
            return ! $admin->mustSetUpTwoFactor() && ! $admin->passwordChangeOverdue() && $admin->can('view-logs');
        });
    }
}
