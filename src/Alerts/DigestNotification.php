<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/**
 * Sent right away, never queued, like the alerts. Only first lines of alerts and counts: never a trace or a context.
 *
 * @internal
 */
class DigestNotification extends Notification
{
    /**
     * @param  list<string>  $open  subjects of the alerts still open
     * @param  list<string>  $counts  of the last 24 hours, grouped with counts
     * @param  list<string>  $resolved  subjects of the recoveries since the last digest
     */
    public function __construct(
        public readonly array $open,
        public readonly array $counts,
        public readonly array $resolved,
        public readonly int $muted,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function subject(): string
    {
        return '['.config('app.name').'] Spyglass '.$this->heading();
    }

    protected function heading(): string
    {
        return 'daily digest: '.count($this->open).' open, '.count($this->resolved).' resolved';
    }

    /**
     * The Alerts page. Null when the dashboard routes are not registered.
     */
    public function url(): ?string
    {
        return Route::has('spyglass.index') ? rtrim(route('spyglass.index'), '/').'/alerts' : null;
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->subject())->markdown('spyglass::mail.digest', [
            'heading' => ucfirst($this->heading()),
            'sections' => array_filter(['Open alerts' => $this->open, 'Last 24 hours' => $this->counts, 'Resolved since the last digest' => $this->resolved]),
            'muted' => $this->muted,
            'url' => $this->url(),
        ]);
    }
}
