<?php

namespace App\Http\Controllers\Setting;

use App\Functions\FlashMessages\Toast;
use App\Http\Controllers\Controller;
use App\Services\Security\ForceAdminCredentialResetService;
use App\Services\Security\InactiveExchangeSessionService;
use Illuminate\Http\Request;

class SecuritySettingsController extends Controller
{
    public function index(Request $request, InactiveExchangeSessionService $sessions, ForceAdminCredentialResetService $adminReset)
    {
        $tab = in_array($request->query('tab'), ['sessions', 'admins'], true)
            ? $request->query('tab')
            : 'sessions';

        return view('dashboard.setting.security.index', [
            'stats' => $sessions->summary(),
            'adminReset' => $adminReset->summary(),
            'tab' => $tab,
        ]);
    }

    public function revokeIdleSessions(InactiveExchangeSessionService $sessions)
    {
        $result = $sessions->revoke();

        if ($result['deleted_tokens'] === 0) {
            Toast::message('نشست غیرفعالی برای حذف پیدا نشد.')->warning()->notify();

            return redirect()->route('admin.security-settings.index');
        }

        Toast::message(sprintf(
            'توکن %s کاربر غیرفعال منقضی و حذف شد (%s توکن). کاربران فعال %d دقیقه اخیر سر جایشان ماندند.',
            number_format($result['affected_users']),
            number_format($result['deleted_tokens']),
            InactiveExchangeSessionService::IDLE_MINUTES
        ))->success()->duration(5)->notify();

        return redirect()->route('admin.security-settings.index');
    }

    public function forceAdminCredentialReset(ForceAdminCredentialResetService $adminReset)
    {
        $result = $adminReset->force();

        Toast::message(sprintf(
            'برای %s ادمین تغییر گذرواژه و ست کردن دوباره 2FA اجباری شد. تا انجام این دو کار هیچ بخشی از پنل دیده نمی‌شود.',
            number_format($result['admins'])
        ))->success()->duration(5)->notify();

        return redirect()->route('admin.profile.password.edit');
    }
}
