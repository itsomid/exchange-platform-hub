<?php

namespace App\Services\Dashboard;

use App\Enums\RefExchangeSellStatusEnum;
use App\Enums\TicketStatusEnum;
use App\Enums\WithdrawalStatusEnum;
use App\Models\Admin;
use App\Models\Currency;
use App\Models\LockedBalanceDetail;
use App\Models\OTCOrder;
use App\Models\SpotTrade;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Withdrawal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * "Action center" of the admin dashboard: everything that waits on an admin.
 *
 * A withdrawal in status `pending` is NOT waiting for approval: it is the short-lived
 * state before it is queued, so one that stays there is stuck. Approval-needed
 * withdrawals are `awaiting_approval`.
 */
class PendingActionService
{
    public const STUCK_PENDING_MINUTES = 10;
    public const STUCK_QUEUED_MINUTES = 30;
    public const STUCK_PROCESSING_MINUTES = 60;
    public const SPOT_REF_PENDING_MINUTES = 5;
    public const FAILED_WITHDRAWAL_DAYS = 7;
    public const ITEMS_LIMIT = 50;

    /** type => [label, hint, icon, color, permission (null = every admin)] */
    public const TYPES = [
        'withdrawal_approval' => ['برداشت‌های منتظر تایید', 'مبلغ بالاتر از سقف برداشت خودکار', 'fa-hourglass-half', 'warning', 'withdrawal'],
        'withdrawal_stuck' => ['برداشت‌های گیرکرده', 'تکمیل نشده، مانده در صف یا بدون پاسخ HD Wallet', 'fa-triangle-exclamation', 'danger', 'withdrawal'],
        'withdrawal_failed' => ['برداشت‌های ناموفق', 'ناموفق در ' . self::FAILED_WITHDRAWAL_DAYS . ' روز اخیر', 'fa-circle-xmark', 'danger', 'withdrawal'],
        'otc_ref_exchange' => ['OTC در انتظار صرافی مرجع', 'خرید/فروش در صرافی مرجع تکمیل نشده', 'fa-right-left', 'warning', 'otc_order'],
        'spot_ref_exchange' => ['Spot در انتظار صرافی مرجع', 'خرید/فروش در صرافی مرجع تکمیل نشده', 'fa-chart-line', 'warning', 'spot'],
        'ticket' => ['تیکت‌های منتظر پاسخ', 'باز، در حال بررسی یا منتظر پشتیبانی', 'fa-headset', 'primary', null],
    ];

    /** Groups the admin may see, each with its count. */
    public function summary(Admin $admin): array
    {
        $groups = [];

        foreach ($this->visibleTypes($admin) as $type) {
            [$label, $hint, $icon, $color] = self::TYPES[$type];

            $groups[] = [
                'type' => $type,
                'label' => $label,
                'hint' => $hint,
                'icon' => $icon,
                'color' => $color,
                'count' => $this->query($type)->count(),
                'url' => $this->viewAllUrl($type),
            ];
        }

        return $groups;
    }

    public function canSee(Admin $admin, string $type): bool
    {
        return in_array($type, $this->visibleTypes($admin), true);
    }

    /** The newest items of one group, in one shape the dashboard modal renders. */
    public function items(string $type): array
    {
        $query = $this->query($type);
        $total = (clone $query)->count();

        $items = match ($type) {
            'withdrawal_approval', 'withdrawal_stuck', 'withdrawal_failed' => $this->withdrawalItems($query),
            'otc_ref_exchange' => $this->otcItems($query),
            'spot_ref_exchange' => $this->spotItems($query),
            'ticket' => $this->ticketItems($query),
        };

        return [
            'type' => $type,
            'label' => self::TYPES[$type][0],
            'total' => $total,
            'items' => $items,
            'url' => $this->viewAllUrl($type),
        ];
    }

    private function visibleTypes(Admin $admin): array
    {
        return array_keys(array_filter(
            self::TYPES,
            fn (array $meta) => $meta[4] === null || $admin->can($meta[4])
        ));
    }

    private function query(string $type): Builder
    {
        return match ($type) {
            'withdrawal_approval' => Withdrawal::query()
                ->where('status', WithdrawalStatusEnum::AWAITING_APPROVAL),

            'withdrawal_stuck' => Withdrawal::query()->where(function (Builder $q) {
                $q->where(fn (Builder $q) => $q
                    ->where('status', WithdrawalStatusEnum::PENDING)
                    ->where('created_at', '<', now()->subMinutes(self::STUCK_PENDING_MINUTES)))
                    ->orWhere(fn (Builder $q) => $q
                        ->where('status', WithdrawalStatusEnum::QUEUED)
                        ->where('updated_at', '<', now()->subMinutes(self::STUCK_QUEUED_MINUTES)))
                    ->orWhere(fn (Builder $q) => $q
                        ->where('status', WithdrawalStatusEnum::PROCESSING)
                        ->where('updated_at', '<', now()->subMinutes(self::STUCK_PROCESSING_MINUTES)));
            }),

            'withdrawal_failed' => Withdrawal::query()
                ->where('status', WithdrawalStatusEnum::FAILED)
                ->where('updated_at', '>=', now()->subDays(self::FAILED_WITHDRAWAL_DAYS)),

            'otc_ref_exchange' => OTCOrder::query()
                ->withoutGlobalScope('withTotalValue')
                ->whereIn('ref_exchange_sell_status', [RefExchangeSellStatusEnum::PENDING, RefExchangeSellStatusEnum::FAILED]),

            'spot_ref_exchange' => SpotTrade::query()->where(function (Builder $q) {
                $q->where('ref_exchange_sell_status', RefExchangeSellStatusEnum::FAILED)
                    ->orWhere(fn (Builder $q) => $q
                        ->where('ref_exchange_sell_status', RefExchangeSellStatusEnum::PENDING)
                        ->where('updated_at', '<', now()->subMinutes(self::SPOT_REF_PENDING_MINUTES)));
            }),


            'ticket' => Ticket::query()->whereIn('status', [
                TicketStatusEnum::OPEN,
                TicketStatusEnum::InProgress,
                TicketStatusEnum::REOPENED,
                TicketStatusEnum::WaitingForSupport,
            ]),
        };
    }

    private function viewAllUrl(string $type): string
    {
        $withdrawals = fn (string $status) => route('admin.withdrawal.index', [
            'status' => $status,
            'show_exchange_user_withdrawals' => 1,
        ]);

        return match ($type) {
            'withdrawal_approval' => $withdrawals(WithdrawalStatusEnum::AWAITING_APPROVAL->value),
            'withdrawal_stuck' => $withdrawals(WithdrawalStatusEnum::PENDING->value),
            'withdrawal_failed' => $withdrawals(WithdrawalStatusEnum::FAILED->value),
            'otc_ref_exchange' => route('admin.otc_orders.index', ['ref_exchange_status' => 'pending,failed']),
            'spot_ref_exchange' => route('admin.spot_trades.index', ['ref_exchange_status' => 'pending,failed']),
            'ticket' => route('admin.tickets.index'),
        };
    }

    private function withdrawalItems(Builder $query): array
    {
        $withdrawals = $query->with('user')->latest('id')->limit(self::ITEMS_LIMIT)->get();

        $lockedIds = LockedBalanceDetail::query()
            ->whereIn('withdrawal_id', $withdrawals->pluck('id'))
            ->pluck('withdrawal_id')
            ->flip();

        $logos = $this->logos($withdrawals->pluck('currency_symbol'));

        return $withdrawals->map(fn (Withdrawal $w) => [
            'id' => $w->id,
            'title' => '#' . $w->id,
            'subtitle' => $this->userLabel($w->user),
            'amount' => formatNumberTrimZeros($w->amount),
            'symbol' => $w->currency_symbol,
            'logo' => $logos[$w->currency_symbol] ?? Currency::logoUrl(null),
            'status' => $w->status->label(),
            'status_color' => $w->status->color(),
            'reason' => $this->withdrawalReason($w, $lockedIds->has($w->id)),
            'time' => $w->created_at?->diffForHumans(),
            'url' => route('admin.withdrawal.index', [
                'status' => $w->status->value,
                'user' => $w->user_id,
                'show_exchange_user_withdrawals' => 1,
            ]),
        ])->all();
    }

    private function withdrawalReason(Withdrawal $w, bool $hasLockedBalance): string
    {
        $lock = $hasLockedBalance ? 'مبلغ در کیف پول کاربر مسدود است.' : 'مبلغی مسدود نیست.';

        return match ($w->status) {
            WithdrawalStatusEnum::AWAITING_APPROVAL => 'مبلغ بالاتر از سقف برداشت خودکار است و منتظر تایید ادمین است.',
            WithdrawalStatusEnum::PENDING => 'رکورد ثبت شده اما هیچ‌وقت به صف ارسال نرسیده (ایجاد ناقص). ' . $lock,
            WithdrawalStatusEnum::QUEUED => 'بیش از ' . self::STUCK_QUEUED_MINUTES . ' دقیقه در صف ارسال مانده؛ جاب برداشت پردازش نشده. ' . $lock,
            WithdrawalStatusEnum::PROCESSING => 'بیش از ' . self::STUCK_PROCESSING_MINUTES . ' دقیقه در حال پردازش است و تاییدی از HD Wallet نرسیده. ' . $lock,
            default => $w->description ?: 'بدون توضیح',
        };
    }

    private function otcItems(Builder $query): array
    {
        $orders = $query->with(['user', 'market'])->latest('id')->limit(self::ITEMS_LIMIT)->get();
        $logos = $this->logos($orders->pluck('market.base_currency'));

        return $orders->map(fn (OTCOrder $o) => [
            'id' => $o->id,
            'title' => '#' . $o->id . ' · ' . $this->pairLabel($o->market) . ' · ' . ($o->type->value === 'sell' ? 'فروش' : 'خرید'),
            'subtitle' => $this->userLabel($o->user),
            'amount' => formatNumberTrimZeros($o->quantity),
            'symbol' => $o->market?->base_currency,
            'logo' => $logos[$o->market?->base_currency] ?? Currency::logoUrl(null),
            'status' => $o->ref_exchange_sell_status->label(),
            'status_color' => $o->ref_exchange_sell_status->color(),
            'reason' => $o->ref_exchange_description ?: 'معامله برای کاربر انجام شده ولی سفارش متناظر در صرافی مرجع ثبت نشده است.',
            'time' => $o->created_at?->diffForHumans(),
            'url' => route('admin.otc_orders.index', ['from_id' => $o->id, 'to_id' => $o->id]),
        ])->all();
    }

    private function spotItems(Builder $query): array
    {
        $trades = $query->with(['market', 'makerOrder', 'takerOrder'])->latest('id')->limit(self::ITEMS_LIMIT)->get();
        $logos = $this->logos($trades->pluck('market.base_currency'));

        return $trades->map(fn (SpotTrade $t) => [
            'id' => $t->id,
            'title' => '#' . $t->id . ' · ' . $this->pairLabel($t->market) . ' · ' . ($t->refExchangeHedgeSide() === 'buy' ? 'خرید' : 'فروش'),
            'subtitle' => 'معامله Spot با ربات',
            'amount' => formatNumberTrimZeros($t->quantity),
            'symbol' => $t->market?->base_currency,
            'logo' => $logos[$t->market?->base_currency] ?? Currency::logoUrl(null),
            'status' => $t->ref_exchange_sell_status->label(),
            'status_color' => $t->ref_exchange_sell_status->color(),
            'reason' => $t->ref_exchange_sell_status === RefExchangeSellStatusEnum::FAILED
                ? 'ارسال سفارش به صرافی مرجع ناموفق بود.'
                : 'بیش از ' . self::SPOT_REF_PENDING_MINUTES . ' دقیقه در انتظار ثبت در صرافی مرجع است.',
            'time' => $t->created_at?->diffForHumans(),
            'url' => route('admin.spot_trades.index', ['ref_exchange_status' => $t->ref_exchange_sell_status->value]),
        ])->all();
    }

    private function ticketItems(Builder $query): array
    {
        return $query->with('user')->latest('id')->limit(self::ITEMS_LIMIT)->get()
            ->map(fn (Ticket $t) => [
                'id' => $t->id,
                'title' => '#' . ($t->ticket_number ?: $t->id) . ' · ' . $t->subject,
                'subtitle' => $this->userLabel($t->user),
                'amount' => null,
                'symbol' => null,
                'logo' => null,
                'status' => $t->status->label(),
                'status_color' => $t->status->color(),
                'reason' => null,
                'time' => $t->created_at?->diffForHumans(),
                'url' => route('admin.ticket.replies.index', $t),
            ])->all();
    }

    private function logos(Collection $symbols): array
    {
        return Currency::query()
            ->whereIn('symbol', $symbols->filter()->unique()->values())
            ->get(['symbol', 'logo'])
            ->mapWithKeys(fn (Currency $c) => [$c->symbol => $c->coinLogo()])
            ->all();
    }

    private function userLabel(?User $user): string
    {
        if (! $user) {
            return 'کاربر نامشخص';
        }

        $name = trim($user->first_name . ' ' . $user->last_name);

        return ($name !== '' ? $name . ' · ' : '') . ($user->email ?: $user->mobile ?: '#' . $user->id);
    }

    private function pairLabel($market): string
    {
        return $market ? $market->base_currency . '/' . $market->quote_currency : '—';
    }
}
