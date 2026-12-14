<?php

namespace Keepsuit\Spyglass\Modules\Notifications;

/**
 * One mail or notification handed to one channel, as `Spyglass::recordSendWhen()` receives it.
 */
final class Send
{
    /**
     * @param  string|null  $class  the Mailable or Notification class, null for a mail sent without a mailable
     * @param  'sent'|'failed'|'skipped'  $outcome
     * @param  object|null  $notifiable  null for a plain mailable
     * @param  list<string>  $recipients  the mail addresses, unmasked; empty on other channels
     */
    public function __construct(
        public readonly ?string $class,
        public readonly string $channel,
        public readonly string $outcome,
        public readonly ?object $notifiable,
        public readonly array $recipients,
    ) {}
}
