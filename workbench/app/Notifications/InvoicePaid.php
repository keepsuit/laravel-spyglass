<?php

namespace Workbench\App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InvoicePaid extends Notification
{
    public function __construct(public string $order, public bool $send = true) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', ChatChannel::class];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->send;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject("Invoice for order {$this->order} paid")->line('Thank you for your payment.');
    }
}
