<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Sent right away, never queued, like the alerts. Only first lines of alerts and counts: never a trace or a context.
 *
 * @internal
 *
 * @phpstan-type DigestRow array{title: string, note: ?string, path: ?string}
 */
class DigestNotification extends Notification
{
    /**
     * @param  list<DigestRow>  $open  the alerts still open
     * @param  list<string>  $counts  of the last 24 hours, grouped with counts
     * @param  list<DigestRow>  $resolved  the recoveries since the last digest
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
        return '['.config('app.name').'] Spyglass daily digest: '.count($this->open).' open, '.count($this->resolved).' resolved';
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
        $dashboard = Route::has('spyglass.index') ? rtrim(route('spyglass.index'), '/') : null;
        $rows = fn (array $rows) => array_map(fn (array $row) => [
            'title' => $row['title'],
            'note' => $row['note'],
            'url' => $dashboard === null || $row['path'] === null ? null : "{$dashboard}/{$row['path']}",
        ], $rows);

        return (new MailMessage)->subject($this->subject())->view(['spyglass::mail.digest', 'spyglass::mail.digest-text'], [
            'heading' => 'Daily digest',
            'context' => config('app.name').' · '.app()->environment().' · '.count($this->open).' open, '.count($this->resolved).' resolved',
            'button' => 'Open the alerts',
            'url' => $this->url(),
            'open' => $rows($this->open),
            // `App\Jobs\SyncCrm: 4 failed jobs`: the count in a column of its own.
            'counts' => array_map(fn (string $line) => str_contains($line, ': ')
                ? ['title' => Str::beforeLast($line, ': '), 'note' => Str::afterLast($line, ': ')]
                : ['title' => $line, 'note' => null], $this->counts),
            'resolved' => $rows($this->resolved),
            'muted' => $this->muted,
        ]);
    }
}
