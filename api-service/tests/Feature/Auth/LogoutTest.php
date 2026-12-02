<?php

use App\Http\Resources\V1\Profile\ActiveSessionCollection;
use App\Models\User;
use App\Services\Profile\DTO\UserActiveSessionsResponseDTO;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

it('deletes the current token on logout so the same bearer cannot be reused', function () {
    $user = logoutVerifiedUser();
    [$plain] = logoutDesktopToken($user);

    $this->withToken($plain)
        ->postJson(route('logout'))
        ->assertOk()
        ->assertJsonPath('message', __('auth.logout.success'));

    $this->assertDatabaseMissing('personal_access_tokens', [
        'tokenable_id' => $user->id,
    ]);

    $this->app['auth']->forgetGuards();

    $this->withToken($plain)
        ->getJson(route('user.show'))
        ->assertUnauthorized();
});

it('lets an unverified user log out', function () {
    $user = User::factory()->create(['email_verified_at' => null]);
    [$plain] = logoutDesktopToken($user);

    $this->withToken($plain)->postJson(route('logout'))->assertOk();

    expect(PersonalAccessToken::query()->where('tokenable_id', $user->id)->exists())->toBeFalse();
});

it('leaves another device token valid after logout', function () {
    $user = logoutVerifiedUser();
    [$current] = logoutDesktopToken($user);
    [$other, $otherId] = logoutDesktopToken($user);

    $this->withToken($current)->postJson(route('logout'))->assertOk();

    $this->withToken($other)->getJson(route('user.show'))->assertOk();
    expect(PersonalAccessToken::query()->whereKey($otherId)->exists())->toBeTrue();
});

it('revokes one session by id and refuses another user token', function () {
    $user = logoutVerifiedUser();
    $otherUser = logoutVerifiedUser();
    [$current] = logoutDesktopToken($user);
    [, $secondId] = logoutDesktopToken($user);
    [, $foreignId] = logoutDesktopToken($otherUser);

    $this->withToken($current)
        ->deleteJson(route('user.sessions.destroy', ['tokenId' => $foreignId]))
        ->assertNotFound();

    expect(PersonalAccessToken::query()->whereKey($foreignId)->exists())->toBeTrue();

    $this->withToken($current)
        ->deleteJson(route('user.sessions.destroy', ['tokenId' => $secondId]))
        ->assertOk();

    expect(PersonalAccessToken::query()->whereKey($secondId)->exists())->toBeFalse();
    $this->withToken($current)->getJson(route('user.show'))->assertOk();
});

it('revokes every session except the current one', function () {
    $user = logoutVerifiedUser();
    [$current, $currentId] = logoutDesktopToken($user);
    [, $otherId] = logoutDesktopToken($user);

    $this->withToken($current)
        ->deleteJson(route('user.sessions.destroy-others'))
        ->assertOk();

    expect(PersonalAccessToken::query()->whereKey($currentId)->exists())->toBeTrue()
        ->and(PersonalAccessToken::query()->whereKey($otherId)->exists())->toBeFalse();
});

it('exposes the session id so a client can revoke that device', function () {
    $session = (new UserActiveSessionsResponseDTO)
        ->setId(15)
        ->setLoginAt(now())
        ->setLocation('Local')
        ->setPlatform('Windows')
        ->setBrowser('Chrome')
        ->setIp('127.0.0.1')
        ->setIsActive(true);

    $payload = (new ActiveSessionCollection(collect([$session])))->toArray(request());

    expect($payload[0]['id'])->toBe(15)
        ->and($payload[0]['is_active'])->toBeTrue();
});

it('prunes expired sanctum tokens and keeps live ones', function () {
    $user = logoutVerifiedUser();
    $expired = $user->createToken('desktop', ['*'], now()->subMinute())->accessToken;
    $live = $user->createToken('desktop', ['*'], now()->addHour())->accessToken;

    $this->artisan('sanctum:prune-expired --hours=0')->assertSuccessful();

    expect(PersonalAccessToken::query()->whereKey($expired->id)->exists())->toBeFalse()
        ->and(PersonalAccessToken::query()->whereKey($live->id)->exists())->toBeTrue();
});

it('schedules expired token pruning at 1am Tehran', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'sanctum:prune-expired'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 1 * * *')
        ->and($event->timezone)->toBe('Asia/Tehran')
        ->and((string) $event->command)->toContain('--hours=0');
});

function logoutVerifiedUser(): User
{
    return User::factory()->create([
        'email_verified_at' => now(),
    ]);
}

function logoutDesktopToken(User $user): array
{
    $issued = $user->createToken('desktop', ['*'], now()->addHour());
    $issued->accessToken->forceFill([
        'ip' => '127.0.0.1',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0',
    ])->save();

    return [$issued->plainTextToken, $issued->accessToken->id];
}
