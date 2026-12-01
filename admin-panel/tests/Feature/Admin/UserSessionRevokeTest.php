<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CheckUserActivation;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class UserSessionRevokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_the_user_security_page(): void
    {
        $user = User::factory()->create();

        $this->get(route('admin.user.security', $user))->assertRedirect();
    }

    public function test_security_page_offers_revoke_for_active_sessions_only(): void
    {
        $admin = Admin::factory()->create();
        $user = User::factory()->create();
        $active = $this->token($user, now()->addHour());
        $expired = $this->token($user, now()->subMinute());

        $this->as($admin)
            ->get(route('admin.user.security', $user))
            ->assertOk()
            ->assertSee('خروج کاربر از پنل', false)
            ->assertSee('مدیریت نشست‌ها', false)
            ->assertSee('خروج از تمام دستگاه‌ها', false)
            ->assertSee('ابطال همه نشست‌ها', false)
            ->assertSee('منقضی', false)
            ->assertSee(route('admin.user.sessions.destroy', ['user' => $user, 'session' => $active->id]), false)
            ->assertDontSee(route('admin.user.sessions.destroy', ['user' => $user, 'session' => $expired->id]), false);
    }

    public function test_admin_can_revoke_one_session_without_touching_another_user(): void
    {
        $admin = Admin::factory()->create();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $target = $this->token($user, now()->addHour());
        $kept = $this->token($user, now()->addHour());
        $foreign = $this->token($other, now()->addHour());

        $this->as($admin)
            ->delete(route('admin.user.sessions.destroy', ['user' => $user, 'session' => $foreign->id]))
            ->assertRedirect();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $foreign->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $target->id]);

        $this->as($admin)
            ->delete(route('admin.user.sessions.destroy', ['user' => $user, 'session' => $target->id]))
            ->assertRedirect();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $target->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $kept->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $foreign->id]);
    }

    public function test_admin_can_revoke_every_session_of_one_user(): void
    {
        $admin = Admin::factory()->create();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $first = $this->token($user, now()->addHour());
        $second = $this->token($user, now()->subMinute());
        $foreign = $this->token($other, now()->addHour());

        $this->as($admin)
            ->delete(route('admin.user.sessions.destroy-all', $user))
            ->assertRedirect();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $first->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $second->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $foreign->id]);
    }

    public function test_changing_the_user_password_revokes_all_of_that_user_sessions(): void
    {
        $admin = Admin::factory()->create();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $token = $this->token($user, now()->addHour());
        $foreign = $this->token($other, now()->addHour());

        $this->as($admin)
            ->patch(route('admin.user.password.update', $user), [
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertRedirect();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $foreign->id]);
    }

    private function as(Admin $admin): static
    {
        $admin->setAttribute('avatar', null);
        $this->withoutMiddleware([
            CheckUserActivation::class,
            VerifyCsrfToken::class,
        ]);

        return $this->actingAs($admin, 'admin');
    }

    private function token(User $user, \Carbon\Carbon $expiresAt): PersonalAccessToken
    {
        $token = $user->createToken('desktop')->accessToken;
        $token->forceFill([
            'ip' => '127.0.0.1',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0.0.0 Safari/537.36',
            'last_used_at' => now(),
            'expires_at' => $expiresAt,
        ])->save();

        return $token->fresh();
    }
}
