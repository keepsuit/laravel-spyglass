<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class InvoicePaid extends Notification
{
    /**
     * @param  list<string>  $channels
     */
    public function __construct(public array $channels = ['mail', ChatChannel::class], public bool $send = true, public ?string $mailer = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->channels;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return $this->send;
    }

    public function toMail(object $notifiable): MailMessage|Mailable
    {
        return (new MailMessage)->mailer($this->mailer)->subject('Invoice paid')->line('Secret body');
    }
}
