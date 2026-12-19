<?php

namespace App\Notifications;

use App\Models\Withdrawal;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WithdrawalFailed extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param string $sentAmount Amount sent to the HD wallet, after fees
     */
    public function __construct(
        private Withdrawal $withdrawal,
        private string $sentAmount,
        private string $reason
    ) {
        $this->onQueue('api-email');
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toDatabase($notifiable): array
    {
        $user = $this->withdrawal->user;

        return [
            'message' => 'برداشت #'.$this->withdrawal->id.' ('.$this->formatAmount($this->sentAmount).' روی شبکه '.$this->network().') برای کاربر '.$user->username.' (ID: '.$user->id.') با خطا مواجه شد. علت: '.$this->reason,
            'url' => '/transactions',
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $user = $this->withdrawal->user;

        return (new MailMessage)
            ->subject('خطا در برداشت '.$this->withdrawal->currency_symbol.' روی شبکه '.$this->network().' - برداشت #'.$this->withdrawal->id)
            ->view('mail.withdrawal.withdrawal-failed', [
                'title' => 'خطا در برداشت '.$this->withdrawal->currency_symbol,
                'details' => [
                    'شناسه برداشت' => '#'.$this->withdrawal->id,
                    'کاربر' => $user->username.' (ID: '.$user->id.')',
                    'شبکه برداشت' => $this->network(),
                    'مبلغ درخواستی کاربر' => $this->formatAmount($this->withdrawal->amount),
                    'مبلغ ارسالی پس از کسر کارمزد' => $this->formatAmount($this->sentAmount),
                    'آدرس مقصد' => $this->withdrawal->address,
                ],
                'reason' => $this->reason,
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return [];
    }

    private function network(): string
    {
        return $this->withdrawal->currencyChain->chain_name;
    }

    private function formatAmount(string $amount): string
    {
        return formatNumberTrimZeros($amount, 8).' '.$this->withdrawal->currency_symbol;
    }
}
