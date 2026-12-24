<?php

use App\Mail\ResetTwoFactorMail;
use App\Models\User;
use App\Services\ResetTwoFactorService;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

/**
 * The holes used in, or found after, the break-in of 2026-12-24.
 */
uses(RefreshDatabase::class);

class PlantedObject
{
    public static bool $created = false;

    public function __wakeup(): void
    {
        self::$created = true;
    }
}

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    PlantedObject::$created = false;
    $this->withoutMiddleware(ThrottleRequestsWithRedis::class);
});

it('never turns a two factor reset token into an object, even with the right APP_KEY', function () {
    $this->postJson('/api/v1/auth/2fa/reset/disable', ['email' => 'a@example.com', 'token' => encrypt(new PlantedObject)])
        ->assertStatus(400);

    expect(PlantedObject::$created)->toBeFalse();
});

it('rejects malformed two factor reset tokens', function (mixed $token, int $status) {
    $this->postJson('/api/v1/auth/2fa/reset/disable', ['email' => 'a@example.com', 'token' => $token])->assertStatus($status);
})->with([
    'garbage' => ['garbage', 400],
    'array' => [['x'], 422],
]);

it('rejects a two factor reset token without an ip', function () {
    $this->postJson('/api/v1/auth/2fa/reset/disable', ['email' => 'a@example.com', 'token' => Crypt::encryptString('abc')])->assertStatus(400);
});

it('still disables two factor with the mailed token', function () {
    Mail::fake();
    $user = User::factory()->create(['two_factor_secret' => 'secret']);
    $service = app(ResetTwoFactorService::class);

    $service->requestDisable($user->email, '10.0.0.1');
    $token = null;
    $grab = function (ResetTwoFactorMail $mail) use (&$token) {
        return (bool) $token = (new ReflectionProperty($mail, 'encryptedToken'))->getValue($mail);
    };
    count(Mail::queued(ResetTwoFactorMail::class, $grab)) || Mail::sent(ResetTwoFactorMail::class, $grab);

    $service->disable($user->email, $token, '10.0.0.1');

    expect($user->fresh()->two_factor_secret)->toBeNull();
});

it('has no public test routes', function (string $url) {
    $this->get($url)->assertNotFound();
})->with(['/mehdi', '/test-mehdi', '/test-redis-orders', '/test-create-redis-order', '/test-orderbook-aggregation', '/web-socket', '/test-dis', '/debug-sentry']);

it('keeps the log viewer behind basic auth', function () {
    config(['basic-auth.default.username' => 'ops', 'basic-auth.default.password' => 'right']);

    foreach (['/log-viewer', '/log-viewer/api/files', 'http://localhost/log-viewer/api/files', 'http://localhost.evil.com/log-viewer/api/files'] as $url) {
        $this->get($url)->assertUnauthorized();
    }

    $this->get('/log-viewer/api/files', ['Authorization' => 'Basic '.base64_encode('ops:wrong')])->assertUnauthorized();
    $this->get('/log-viewer/api/files', ['Authorization' => 'Basic '.base64_encode('ops')])->assertUnauthorized();
    $this->get('/log-viewer/api/files', ['Authorization' => 'Basic '.base64_encode('ops:right')])->assertOk();
});

it('keeps the log viewer closed when no password is set', function () {
    config(['basic-auth.default.username' => 'ops', 'basic-auth.default.password' => null]);

    $this->get('/log-viewer/api/files', ['Authorization' => 'Basic '.base64_encode('ops:')])->assertUnauthorized();
});

it('never creates objects from the cache shared with the admin panel', function () {
    $connection = Mockery::mock();
    $connection->shouldReceive('get')->andReturn(serialize(new PlantedObject));
    $redis = Mockery::mock(Factory::class);
    $redis->shouldReceive('connection')->andReturn($connection);
    $this->app->instance('redis', $redis);

    $config = (require config_path('cache.php'))['stores']['shared'];
    Cache::build($config)->get('education-menu');

    expect(PlantedObject::$created)->toBeFalse();
});
