<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AdminSecurityReset
{
    /**
     * After a panel-wide credential reset, only password change then 2FA setup stay reachable.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $admin = Auth::guard('admin')->user();

        if (! $admin instanceof Admin) {
            return $next($request);
        }

        $admin->completeSecurityResetIfReady();
        $admin->refresh();

        if (! $admin->mustCompleteSecurityReset()) {
            return $next($request);
        }

        if ($this->isAllowed($request, $admin)) {
            return $next($request);
        }

        $redirect = $admin->securityResetPasswordPending()
            ? route('admin.profile.password.edit')
            : route('admin.profile.2fa.edit');

        $message = $admin->securityResetPasswordPending()
            ? 'برای استفاده از پنل باید ابتدا گذرواژه خود را تغییر دهید.'
            : 'برای استفاده از پنل باید احراز هویت دو مرحله‌ای را دوباره فعال کنید.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'redirect' => $redirect,
            ], 403);
        }

        return redirect()->to($redirect);
    }

    private function isAllowed(Request $request, Admin $admin): bool
    {
        $route = $request->route()?->getName();

        if (in_array($route, ['logout'], true)) {
            return true;
        }

        if ($admin->securityResetPasswordPending()) {
            return in_array($route, [
                'admin.profile.password.edit',
                'admin.profile.password.update',
            ], true);
        }

        return in_array($route, [
            'admin.profile.2fa.edit',
            'password.confirm',
            'password.confirm.store',
            'password.confirmation',
            'two-factor.enable',
            'two-factor.confirm',
            'two-factor.qr-code',
            'two-factor.secret-key',
            'two-factor.recovery-codes',
            'two-factor.regenerate-recovery-codes',
        ], true);
    }
}
