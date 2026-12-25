<?php

namespace App\Services\Security;

use App\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ForceAdminCredentialResetService
{
    /**
     * @return array{admins: int, pending: int}
     */
    public function summary(): array
    {
        return [
            'admins' => Admin::query()->count(),
            'pending' => Admin::query()->whereNotNull('force_security_reset_at')->count(),
        ];
    }

    /**
     * Force every admin, including the actor, to change password and set up 2FA again.
     *
     * @return array{admins: int}
     */
    public function force(): array
    {
        $now = now();
        $count = 0;

        DB::transaction(function () use ($now, &$count) {
            Admin::query()->orderBy('id')->each(function (Admin $admin) use ($now, &$count) {
                $admin->forceFill([
                    'force_security_reset_at' => $now,
                    'password_changed_at' => null,
                    'password_change_deadline_at' => null,
                    'two_factor_secret' => null,
                    'two_factor_recovery_codes' => null,
                    'two_factor_confirmed_at' => null,
                    'remember_token' => Str::random(60),
                ])->save();
                $count++;
            });
        });

        return ['admins' => $count];
    }
}
