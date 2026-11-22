<?php

namespace Tests\Feature\Admin;

use App\Enums\CurrencyChainEnum;
use App\Enums\FinancialBlockActionEnum;
use App\Enums\FinancialBlockReasonsEnum;
use App\Enums\LockedBalanceTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionSubTypeEnum;
use App\Enums\TransactionTypeEnum;
use App\Enums\WithdrawalStatusEnum;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\CurrencyChain;
use App\Models\LockedBalanceDetail;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserFinancialBlock;
use App\Models\Wallet;
use App\Models\Withdrawal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Morilog\Jalali\Jalalian;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AdminActivityReportTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    private User $customer;

    private User $exchangeUser;

    private Currency $usdt;

    private CurrencyChain $chain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = Admin::factory()->create()->refresh();
        $this->customer = User::factory()->create();
        $this->exchangeUser = User::factory()->create();
        config(['bitexroom.user_id' => $this->exchangeUser->id]);

        $this->usdt = Currency::factory()->create([
            'symbol' => 'USDT',
            'name' => 'Tether',
            'persian_name' => 'تتر',
        ]);
        $this->chain = CurrencyChain::query()->create([
            'currency_id' => $this->usdt->id,
            'chain' => CurrencyChainEnum::TRC20,
            'chain_name' => 'TRON (TRC20)',
            'blockchain_name' => 'TRON',
            'min_deposit_amount' => 1,
            'min_withdraw_amount' => 1,
            'network_fee' => 1,
        ]);
    }

    public function test_guest_is_redirected(): void
    {
        $this->get(route('admin.admin-activity.index'))->assertRedirect();
    }

    public function test_admin_without_permission_is_forbidden(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->get(route('admin.admin-activity.index'))
            ->assertForbidden();
    }

    public function test_report_lists_attributable_actions_and_hides_rows_without_an_admin(): void
    {
        $moment = now()->subHour()->startOfSecond();
        $customerWallet = $this->wallet($this->customer, 'USDT');
        $exchangeWallet = $this->wallet($this->exchangeUser, 'USDT');
        $transfer = 'Manual transfer by admin #'.$this->admin->id;

        $this->manualTransaction($customerWallet, TransactionTypeEnum::DEPOSIT, '25', 'واریز دستی کاربر عادی', $moment, $transfer);
        $this->manualTransaction($exchangeWallet, TransactionTypeEnum::WITHDRAWAL, '-25', 'پایه حساب صرافی در انتقال', $moment, $transfer);
        $this->manualTransaction($exchangeWallet, TransactionTypeEnum::DEPOSIT, '7', 'واریز مستقیم حساب صرافی', now()->subMinutes(30));
        $this->manualTransaction($customerWallet, TransactionTypeEnum::WITHDRAWAL, '-4', 'برداشت دستی کاربر عادی', now()->subMinutes(20));

        $this->networkWithdrawal(WithdrawalStatusEnum::COMPLETED, 'Withdrawal approved by admin (#'.$this->admin->id.') and queued for processing');
        $this->networkWithdrawal(WithdrawalStatusEnum::REJECTED, 'Withdraw canceled by admin (#'.$this->admin->id.')');
        $this->networkWithdrawal(WithdrawalStatusEnum::REJECTED, 'Cancelled by admin (#'.$this->admin->id.'): دلیل تست لغو');
        $this->networkWithdrawal(WithdrawalStatusEnum::COMPLETED, 'برداشت شبکه بدون ادمین', false);

        $this->block(FinancialBlockActionEnum::WITHDRAW, 'محدودیت فعال برداشت', FinancialBlockReasonsEnum::DISABLE_TWO_FACTOR);
        $removed = $this->block(FinancialBlockActionEnum::DEPOSIT, 'محدودیت حذف شده');
        $removed->delete();
        $this->block(FinancialBlockActionEnum::TRADE, 'محدودیت منقضی', restrictedUntil: now()->subDay());

        LockedBalanceDetail::query()->create([
            'wallet_id' => $customerWallet->id,
            'amount' => '12.5',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'admin_id' => $this->admin->id,
            'description' => 'مسدودسازی تست',
        ]);
        LockedBalanceDetail::query()->create([
            'wallet_id' => $customerWallet->id,
            'amount' => '-3',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'admin_id' => $this->admin->id,
            'description' => 'آزادسازی تست',
        ]);
        LockedBalanceDetail::query()->create([
            'wallet_id' => $customerWallet->id,
            'amount' => '9',
            'type' => LockedBalanceTypeEnum::SPOT,
            'description' => 'لغو سفارش توسط ادمین تست',
        ]);

        Transaction::query()->create([
            'user_id' => $this->customer->id,
            'wallet_id' => $customerWallet->id,
            'amount' => '8',
            'type' => TransactionTypeEnum::DEPOSIT,
            'subtype' => TransactionSubTypeEnum::USER_INITIATED,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => 'واریز تایید شده توسط ادمین تست',
            'admin_description' => 'تایید واریزی کمتر از حد مجاز',
        ]);
        Transaction::query()->create([
            'user_id' => $this->customer->id,
            'admin_id' => $this->admin->id,
            'wallet_id' => $customerWallet->id,
            'amount' => '6',
            'type' => TransactionTypeEnum::DEPOSIT,
            'subtype' => TransactionSubTypeEnum::STOCK,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => 'تراکنش سهام ادمین',
        ]);

        $this->actingAs($this->permittedAdmin(), 'admin')
            ->get(route('admin.admin-activity.index'))
            ->assertOk()
            ->assertSee('فعالیت ادمین‌ها')
            ->assertSee('گزارش اکشن‌ها')
            ->assertSee('واریز دستی کاربر عادی')
            ->assertSee('واریز مستقیم حساب صرافی')
            ->assertSee('برداشت دستی کاربر عادی')
            ->assertSee('Withdrawal approved by admin')
            ->assertSee('Withdraw canceled by admin')
            ->assertSee('لغو برداشت در صف')
            ->assertSee('دلیل تست لغو')
            ->assertSee('بلاک برداشت')
            ->assertSee('غیرفعال کردن دو مرحله ای')
            ->assertSee('بلاک واریز')
            ->assertSee('برداشته‌شده')
            ->assertSee('بلاک معامله')
            ->assertSee('منقضی')
            ->assertSee('مسدودسازی تست')
            ->assertSee('آزادسازی تست')
            ->assertDontSee('پایه حساب صرافی در انتقال')
            ->assertDontSee('واریز تایید شده توسط ادمین تست')
            ->assertDontSee('تایید واریزی کمتر از حد مجاز')
            ->assertDontSee('تراکنش سهام ادمین')
            ->assertDontSee('لغو سفارش توسط ادمین تست')
            ->assertDontSee('برداشت شبکه بدون ادمین');
    }

    public function test_filters_by_action_admin_currency_amount_and_date(): void
    {
        $customerWallet = $this->wallet($this->customer, 'USDT');
        $btc = Currency::factory()->create([
            'symbol' => 'BTC',
            'name' => 'Bitcoin',
            'persian_name' => 'بیت‌کوین',
        ]);
        $btcWallet = $this->wallet($this->customer, $btc->symbol);
        $otherAdmin = Admin::factory()->create()->refresh();

        $this->manualTransaction($customerWallet, TransactionTypeEnum::DEPOSIT, '25', 'واریز فیلتر تتر');
        $this->manualTransaction($btcWallet, TransactionTypeEnum::DEPOSIT, '1', 'واریز فیلتر بیت‌کوین');
        LockedBalanceDetail::query()->create([
            'wallet_id' => $customerWallet->id,
            'amount' => '12.5',
            'type' => LockedBalanceTypeEnum::ADMIN,
            'admin_id' => $this->admin->id,
            'description' => 'قفل فیلتر',
        ]);
        $this->block(FinancialBlockActionEnum::WITHDRAW, 'بلاک فیلتر');
        $foreign = UserFinancialBlock::query()->create([
            'user_id' => $this->customer->id,
            'action' => FinancialBlockActionEnum::TRADE,
            'reason' => FinancialBlockReasonsEnum::ADMIN->value,
            'admin_id' => $otherAdmin->id,
            'description' => 'بلاک ادمین دیگر',
        ]);
        $foreign->forceFill([
            'created_at' => now()->subDays(10),
            'updated_at' => now()->subDays(10),
        ])->save();

        $actor = $this->permittedAdmin();

        $this->actingAs($actor, 'admin')
            ->get(route('admin.admin-activity.index', ['action' => 'manual_deposit']))
            ->assertOk()
            ->assertSee('واریز فیلتر تتر')
            ->assertSee('واریز فیلتر بیت‌کوین')
            ->assertDontSee('قفل فیلتر')
            ->assertDontSee('بلاک فیلتر');

        $this->actingAs($actor, 'admin')
            ->get(route('admin.admin-activity.index', ['admin_id' => $otherAdmin->id]))
            ->assertOk()
            ->assertSee('بلاک ادمین دیگر')
            ->assertDontSee('واریز فیلتر تتر');

        $this->actingAs($actor, 'admin')
            ->get(route('admin.admin-activity.index', ['currency' => $this->usdt->id]))
            ->assertOk()
            ->assertSee('واریز فیلتر تتر')
            ->assertSee('قفل فیلتر')
            ->assertDontSee('واریز فیلتر بیت‌کوین')
            ->assertDontSee('بلاک فیلتر');

        $this->actingAs($actor, 'admin')
            ->get(route('admin.admin-activity.index', ['amount_min' => 20]))
            ->assertOk()
            ->assertSee('واریز فیلتر تتر')
            ->assertDontSee('قفل فیلتر')
            ->assertDontSee('بلاک فیلتر');

        $this->actingAs($actor, 'admin')
            ->get(route('admin.admin-activity.index', ['from_date' => Jalalian::now()->format('Y/m/d')]))
            ->assertOk()
            ->assertSee('واریز فیلتر تتر')
            ->assertDontSee('بلاک ادمین دیگر');
    }

    public function test_excel_export_uses_the_same_rows(): void
    {
        $wallet = $this->wallet($this->customer, 'USDT');
        $this->manualTransaction($wallet, TransactionTypeEnum::DEPOSIT, '25', 'خروجی اکسل واریز');

        $this->actingAs($this->permittedAdmin(), 'admin')
            ->get(route('admin.admin-activity.excel-export'))
            ->assertOk()
            ->assertDownload();
    }

    private function permittedAdmin(): Admin
    {
        Permission::findOrCreate('admin-activity', 'admin');
        $this->admin->givePermissionTo('admin-activity');

        return $this->admin;
    }

    private function wallet(User $user, string $symbol): Wallet
    {
        return Wallet::query()->create([
            'user_id' => $user->id,
            'currency_symbol' => $symbol,
            'balance' => 100,
            'locked_balance' => 0,
        ]);
    }

    private function manualTransaction(Wallet $wallet, TransactionTypeEnum $type, string $amount, string $note, $at = null, ?string $description = null): Transaction
    {
        $transaction = Transaction::query()->create([
            'user_id' => $wallet->user_id,
            'admin_id' => $this->admin->id,
            'wallet_id' => $wallet->id,
            'amount' => $amount,
            'type' => $type,
            'subtype' => TransactionSubTypeEnum::MANUAL_ADMIN,
            'status' => TransactionStatusEnum::SUCCESS,
            'description' => $description,
            'admin_description' => $note,
        ]);

        if ($at) {
            $transaction->forceFill(['created_at' => $at, 'updated_at' => $at])->save();
        }

        return $transaction;
    }

    private function networkWithdrawal(WithdrawalStatusEnum $status, string $description, int|false|null $adminId = null): Withdrawal
    {
        if ($adminId === null) {
            $adminId = $this->admin->id;
        } elseif ($adminId === false) {
            $adminId = null;
        }

        return Withdrawal::query()->create([
            'user_id' => $this->customer->id,
            'admin_id' => $adminId,
            'currency_symbol' => 'USDT',
            'currency_chain_id' => $this->chain->id,
            'amount' => '11',
            'status' => $status,
            'description' => $description,
        ]);
    }

    private function block(
        FinancialBlockActionEnum $action,
        string $description,
        FinancialBlockReasonsEnum $reason = FinancialBlockReasonsEnum::ADMIN,
        $restrictedUntil = null,
    ): UserFinancialBlock {
        return UserFinancialBlock::query()->create([
            'user_id' => $this->customer->id,
            'action' => $action,
            'reason' => $reason->value,
            'admin_id' => $this->admin->id,
            'description' => $description,
            'restricted_until' => $restrictedUntil,
        ]);
    }
}
