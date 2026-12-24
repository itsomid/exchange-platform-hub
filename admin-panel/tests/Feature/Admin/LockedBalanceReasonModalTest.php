<?php

namespace Tests\Feature\Admin;

use App\Enums\LockedBalanceTypeEnum;
use App\Http\Middleware\CheckUserActivation;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\LockedBalanceDetail;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class LockedBalanceReasonModalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([CheckUserActivation::class]);

        User::factory()->create();
        $this->user = User::factory()->create();
        Currency::query()->create(['name' => 'Tether', 'persian_name' => 'تتر', 'symbol' => 'USDT']);
        Currency::query()->create(['name' => 'Bitcoin', 'persian_name' => 'بیت کوین', 'symbol' => 'BTC']);
    }

    public function test_inquiry_page_explains_each_locked_portion_and_links_to_that_asset(): void
    {
        $admin = $this->admin(['user.inquiry', 'wallet']);
        $wallet = $this->wallet($this->user, 'USDT', '2500', '1018.91399238');
        $other = $this->wallet($this->user, 'BTC', '2', '0.5');

        LockedBalanceDetail::query()->create([
            'wallet_id' => $wallet->id,
            'amount' => '1000',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'admin_id' => $admin->id,
            'description' => 'مسدود بابت بررسی برداشت مشکوک',
        ]);
        LockedBalanceDetail::query()->create([
            'wallet_id' => $wallet->id,
            'amount' => '18.91399238',
            'type' => LockedBalanceTypeEnum::SPOT,
            'description' => null,
        ]);
        LockedBalanceDetail::query()->create([
            'wallet_id' => $wallet->id,
            'amount' => '50',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'description' => 'دلیل آزادشده که نباید دیده شود',
        ])->delete();
        LockedBalanceDetail::query()->create([
            'wallet_id' => $other->id,
            'amount' => '0.5',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'description' => 'قفل بیت‌کوین برای تست فیلتر',
        ]);

        $response = $this->as($admin)->get(route('admin.inquiry.user-details', $this->user));

        $response->assertOk();
        $response->assertSee('locked-balance-btn', false);
        $response->assertSee('مسدود بابت بررسی برداشت مشکوک');
        $response->assertSee('مسدودسازی بابت سفارش اسپات');
        $response->assertSee('قفل بیت‌کوین برای تست فیلتر');
        $response->assertDontSee('دلیل آزادشده که نباید دیده شود');
        $response->assertSee(route('admin.locked-balance.index', [
            'user' => $this->user->id,
            'currency' => 'USDT',
            'deleted' => '0',
        ]));
        $response->assertSee('جزئیات در دارایی مسدود شده');
    }

    public function test_locked_balance_index_filters_to_the_users_currency(): void
    {
        $admin = $this->admin(['wallet']);
        $wallet = $this->wallet($this->user, 'USDT', '10', '4');
        $btc = $this->wallet($this->user, 'BTC', '1', '1');
        $someone = User::factory()->create();
        $foreign = $this->wallet($someone, 'USDT', '9', '3');

        LockedBalanceDetail::query()->create([
            'wallet_id' => $wallet->id,
            'amount' => '4',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'description' => 'قفل تتر همین کاربر',
        ]);
        LockedBalanceDetail::query()->create([
            'wallet_id' => $btc->id,
            'amount' => '1',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'description' => 'قفل بیت‌کوین همین کاربر',
        ]);
        LockedBalanceDetail::query()->create([
            'wallet_id' => $foreign->id,
            'amount' => '3',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'description' => 'قفل تتر کاربر دیگر',
        ]);

        $response = $this->as($admin)->get(route('admin.locked-balance.index', [
            'user' => $this->user->id,
            'currency' => 'usdt',
            'deleted' => '0',
        ]));

        $response->assertOk();
        $response->assertSee('قفل تتر همین کاربر');
        $response->assertDontSee('قفل بیت‌کوین همین کاربر');
        $response->assertDontSee('قفل تتر کاربر دیگر');
        $response->assertSee('ارز');
        $response->assertSee('USDT');
    }

    private function admin(array $permissions): Admin
    {
        $admin = Admin::factory()->create();
        $admin->setAttribute('avatar', null);

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'admin');
        }
        $admin->givePermissionTo($permissions);

        return $admin;
    }

    private function as(Admin $admin): static
    {
        return $this->actingAs($admin, 'admin')->withSession(['auth.password_confirmed_at' => time()]);
    }

    private function wallet(User $user, string $symbol, string $balance, string $locked): Wallet
    {
        return Wallet::query()->create([
            'user_id' => $user->id,
            'currency_symbol' => $symbol,
            'balance' => $balance,
            'locked_balance' => $locked,
        ]);
    }
}
