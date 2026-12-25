<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CheckUserActivation;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ForceAdminCredentialResetTest extends TestCase
{
    use RefreshDatabase;

    private const CURRENT = 'Current-pass-123!';

    private const STRONG = 'Zx9#kLm2$Qw8vB';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([CheckUserActivation::class]);
        Role::findOrCreate('super_admin', 'admin');
        Role::findOrCreate('admin', 'admin');
        Permission::findOrCreate('setting.int.index', 'admin');
    }

    public function test_only_super_admin_can_open_security_settings(): void
    {
        $staff = $this->staffAdmin();
        $staff->givePermissionTo('setting.int.index');

        $this->as($staff)->get(route('admin.security-settings.index'))->assertForbidden();
        $this->as($staff)->post(route('admin.security-settings.revoke-idle-sessions'))->assertForbidden();
        $this->as($staff)->post(route('admin.security-settings.force-admin-credential-reset'))->assertForbidden();

        $super = $this->superAdmin();

        $this->as($super)->get(route('admin.security-settings.index'))
            ->assertOk()
            ->assertSee('نشست کاربران صرافی', false)
            ->assertSee('بازنشانی امنیتی ادمین‌ها', false);

        $this->as($super)->get(route('admin.security-settings.index', ['tab' => 'admins']))
            ->assertOk()
            ->assertSee('اجبار تغییر گذرواژه و ست دوباره 2FA', false);
    }

    public function test_force_reset_locks_every_admin_including_the_actor(): void
    {
        $super = $this->superAdmin();
        $staff = $this->staffAdmin();

        $this->as($super)->post(route('admin.security-settings.force-admin-credential-reset'))
            ->assertRedirect(route('admin.profile.password.edit'));

        foreach ([$super, $staff] as $admin) {
            $admin = $admin->fresh();
            $this->assertNotNull($admin->force_security_reset_at);
            $this->assertNull($admin->two_factor_secret);
            $this->assertNull($admin->two_factor_recovery_codes);
            $this->assertNull($admin->two_factor_confirmed_at);
            $this->assertTrue($admin->securityResetPasswordPending());
            $this->assertNull($admin->password_changed_at);
        }

        $this->as($super->fresh())->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.profile.password.edit'));
        $this->as($staff->fresh())->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.profile.password.edit'));
        $this->as($super->fresh())->get(route('admin.security-settings.index'))
            ->assertRedirect(route('admin.profile.password.edit'));
        $this->as($super->fresh())->get(route('admin.profile.edit'))
            ->assertRedirect(route('admin.profile.password.edit'));
        $this->as($super->fresh())->get(route('admin.profile.2fa.edit'))
            ->assertRedirect(route('admin.profile.password.edit'));

        $this->as($super->fresh())->get(route('admin.profile.password.edit'))
            ->assertOk()
            ->assertSee('بازنشانی امنیتی پنل فعال است', false)
            ->assertDontSee(route('admin.financial-dashboard'), false);
    }

    public function test_password_then_2fa_unlocks_the_panel(): void
    {
        $super = $this->superAdmin();
        $this->as($super)->post(route('admin.security-settings.force-admin-credential-reset'));

        $locked = $super->fresh();
        $this->as($locked)->patch(route('admin.profile.password.update'), [
            'current_password' => self::CURRENT,
            'password' => self::STRONG,
            'password_confirmation' => self::STRONG,
        ])->assertRedirect(route('admin.profile.2fa.edit'));

        $afterPassword = $locked->fresh();
        $this->assertFalse($afterPassword->securityResetPasswordPending());
        $this->assertTrue($afterPassword->securityResetTwoFactorPending());

        $this->as($afterPassword)->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.profile.2fa.edit'));
        $this->as($afterPassword)->get(route('admin.profile.password.edit'))
            ->assertRedirect(route('admin.profile.2fa.edit'));

        $this->as($afterPassword)->withSession(['auth.password_confirmed_at' => time()])
            ->postJson(route('two-factor.enable'))
            ->assertOk();

        $secret = Fortify::currentEncrypter()->decrypt($afterPassword->fresh()->two_factor_secret);
        $code = app(Google2FA::class)->getCurrentOtp($secret);

        $this->as($afterPassword->fresh())->withSession(['auth.password_confirmed_at' => time()])
            ->postJson(route('two-factor.confirm'), ['code' => $code])
            ->assertOk();

        $unlocked = $afterPassword->fresh();
        $this->as($unlocked)->get(route('admin.dashboard'))->assertOk();
        $this->assertNull($unlocked->fresh()->force_security_reset_at);
        $this->assertTrue($unlocked->fresh()->twoFAStatus());
    }

    public function test_staff_admin_cannot_see_security_settings_in_search_or_menu(): void
    {
        $staff = $this->staffAdmin();
        $staff->givePermissionTo('setting.int.index');
        $staff->setAttribute('avatar', null);

        $this->as($staff)->get(route('admin.profile.edit'))
            ->assertOk()
            ->assertDontSee('تنظیمات امنیتی', false);

        $super = $this->superAdmin();
        $super->setAttribute('avatar', null);

        $this->as($super)->get(route('admin.profile.edit'))
            ->assertOk()
            ->assertSee('تنظیمات امنیتی', false);
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create(['password' => self::CURRENT]);
        $admin->assignRole('super_admin');
        $admin->setAttribute('avatar', null);

        return $admin;
    }

    private function staffAdmin(): Admin
    {
        $admin = Admin::factory()->create(['password' => self::CURRENT]);
        $admin->assignRole('admin');
        $admin->setAttribute('avatar', null);

        return $admin;
    }

    private function as(Admin $admin): static
    {
        return $this->actingAs($admin, 'admin')->withSession(['auth.password_confirmed_at' => time()]);
    }
}
