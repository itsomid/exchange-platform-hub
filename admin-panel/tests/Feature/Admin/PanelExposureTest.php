<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\CheckUserActivation;
use App\Models\Admin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Telescope\Telescope;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Pages that were reachable without a login, mostly because the server ran with APP_ENV=local.
 */
class PanelExposureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([CheckUserActivation::class]);
    }

    public function test_telescope_needs_an_admin_with_view_logs_even_in_local(): void
    {
        $this->app['env'] = 'local';

        $this->assertFalse(Telescope::check(request()));

        $this->actingAs($this->admin(), 'admin');
        $this->assertFalse(Telescope::check(request()));

        $this->actingAs($this->admin(['view-logs']), 'admin');
        $this->assertTrue(Telescope::check(request()));
    }

    public function test_telescope_hides_api_keys_and_cookies(): void
    {
        foreach (['x-api-key', 'cookie', 'set-cookie', 'x-internal-token', 'authorization'] as $header) {
            $this->assertContains($header, Telescope::$hiddenRequestHeaders);
        }
    }

    public function test_log_viewer_api_needs_an_admin_with_view_logs(): void
    {
        $this->getJson('/'.config('log-viewer.route_path').'/api/files')->assertUnauthorized();
        $this->getJson('/'.config('log-viewer.route_path').'/api/logs')->assertUnauthorized();

        $this->actingAs($this->admin(['view-logs']), 'admin')
            ->getJson('/'.config('log-viewer.route_path').'/api/files')
            ->assertOk();
    }

    public function test_login_page_never_prefills_credentials(): void
    {
        $this->app['env'] = 'local';

        $html = $this->get(route('login'))->assertOk()->getContent();

        foreach (['username', 'password'] as $id) {
            preg_match('/<input[^>]*id="'.$id.'"[^>]*>/s', $html, $input);
            $this->assertNotEmpty($input);
            $this->assertStringNotContainsString('value=', $input[0]);
        }
        $this->assertNull(config('auth.default_login'));
    }

    public function test_debug_routes_are_gone(): void
    {
        foreach (['/clean-spot', '/pdf-test', '/test-email'] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_user_note_needs_the_edit_note_permission(): void
    {
        $user = User::factory()->create(['support_description' => 'old']);
        $url = route('admin.user.update-note', $user);

        $this->patchJson($url, ['support_description' => 'x'])->assertUnauthorized();
        $this->patchJson("/api/users/{$user->id}/update_support_description", ['support_description' => 'x'])->assertNotFound();
        $this->getJson("/api/users/{$user->id}/support_description")->assertNotFound();

        $this->actingAs($this->admin(), 'admin')->patchJson($url, ['support_description' => 'x'])->assertForbidden();
        $this->assertSame('old', $user->fresh()->support_description);

        $this->actingAs($this->admin(['user.edit-note']), 'admin')
            ->patchJson($url, ['support_description' => 'new'])
            ->assertNoContent();
        $this->assertSame('new', $user->fresh()->support_description);
    }

    public function test_user_json_has_no_credentials(): void
    {
        $user = User::factory()->create(['two_factor_secret' => 'secret'])->fresh();

        $this->assertEmpty(array_intersect(['password', 'remember_token', 'two_factor_secret'], array_keys($user->toArray())));
    }

    public function test_no_unexpected_route_is_open_to_guests(): void
    {
        $open = collect(Route::getRoutes())
            ->filter(fn ($route) => str_starts_with($route->getActionName(), 'App\\') || $route->getActionName() === 'Closure')
            ->reject(fn ($route) => collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'auth')))
            // Livewire's own static js/css files.
            ->reject(fn ($route) => preg_match('#^livewire-\w+/(js|css)/#', $route->uri()))
            ->map(fn ($route) => $route->uri())
            ->values()
            ->all();

        // Pulse has its own guard (ViewPulse), attached through a middleware group.
        $this->get('/pulse')->assertUnauthorized();
        $this->assertSame([], array_values(array_diff($open, ['/', 'up', 'pulse'])));
    }

    private function admin(array $permissions = []): Admin
    {
        $admin = Admin::factory()->create();

        foreach ($permissions as $permission) {
            $admin->givePermissionTo(Permission::findOrCreate($permission, 'admin'));
        }

        return $admin;
    }
}
