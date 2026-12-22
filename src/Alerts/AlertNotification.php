<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\BlockKit\Blocks\ActionsBlock;
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\SlackMessage;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Support\Text;

/**
 * Sent right away, never queued: an alert for a stuck queue must not wait in it. Never a trace or a context:
 * alerts end up in mailboxes and chats.
 *
 * @internal
 *
 * @phpstan-import-type StoredAlert from AlertRow
 */
class AlertNotification extends Notification
{
    /**
     * @param  string  $condition  `{module}.{condition}`
     * @param  StoredAlert  $alert
     */
    public function __construct(public readonly string $condition, public readonly array $alert, public readonly NotificationKind $kind) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? array_keys($notifiable->routes) : [];
    }

    public function subject(): string
    {
        return '['.config('app.name').'] '.match ($this->kind) {
            NotificationKind::Failing => $this->alert['subject'],
            NotificationKind::Reminder => 'Still failing: '.$this->alert['subject'],
            NotificationKind::Resolved => $this->alert['resolved'],
        };
    }

    /**
     * Details of the failure, or how long it lasted once resolved.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        if ($this->kind === NotificationKind::Resolved) {
            [$since, $until] = [$this->alert['since'], $this->alert['ok_since']];

            return $since === null || $until === null ? [] : [
                'Failed for '.Text::interval(Date::parse($since, 'UTC')->diffInSeconds(Date::parse($until, 'UTC'))).', from '.Digest::time($since).' to '.Digest::time($until),
            ];
        }

        return array_values(array_filter([$this->alert['message'], ...$this->alert['lines']], fn (?string $line) => $line !== null));
    }

    /**
     * The dashboard page, the dashboard itself without one. Null when the dashboard routes are not registered.
     */
    public function url(): ?string
    {
        if (! Route::has('spyglass.index')) {
            return null;
        }

        $url = rtrim(route('spyglass.index'), '/');

        return $this->alert['path'] === null ? $url : $url.'/'.$this->alert['path'];
    }

    /**
     * The Markdown report the "Copy prompt" button of the page copies.
     */
    public function promptUrl(): ?string
    {
        return $this->alert['prompt'] === null || ! Route::has('spyglass.index')
            ? null
            : rtrim(route('spyglass.index'), '/').'/api/'.$this->alert['prompt'];
    }

    /**
     * The Alerts page, where a key is muted.
     */
    public function alertsUrl(): ?string
    {
        return Route::has('spyglass.index') ? rtrim(route('spyglass.index'), '/').'/alerts' : null;
    }

    public function toMail(object $notifiable): MailMessage
    {
        // `Location: app/Foo.php:1` goes in the table, a line with no label in the text.
        $facts = ['Environment' => (string) app()->environment()];
        $text = [];

        foreach ($this->alert['lines'] as $line) {
            if (preg_match('/^(\p{Lu}[^:]{0,60}): (.+)$/u', $line, $match) === 1) {
                $facts[$match[1]] = $match[2];
            } else {
                $text[] = $line;
            }
        }

        return (new MailMessage)->subject($this->subject())->error()->view(['spyglass::mail.alert', 'spyglass::mail.alert-text'], [
            'heading' => $this->kind === NotificationKind::Reminder ? 'Still failing' : 'New alert',
            'context' => config('app.name'),
            'button' => 'View in Spyglass',
            'condition' => $this->condition,
            // As stored: the subject of the mail also names the application.
            'alert' => $this->alert['subject'],
            'detail' => $this->alert['message'],
            'text' => $text,
            'facts' => $facts,
            'url' => $this->url(),
            'promptUrl' => $this->promptUrl(),
            'alertsUrl' => $this->alertsUrl(),
        ]);
    }

    /**
     * Requires `laravel/slack-notification-channel`. A webhook URL or a channel name as the route.
     */
    public function toSlack(object $notifiable): SlackMessage
    {
        $url = $this->url();
        $prompt = $this->promptUrl();

        return (new SlackMessage)
            ->text($this->subject())
            ->sectionBlock(fn (SectionBlock $block) => $block->text(mb_substr(implode("\n", [$this->subject(), ...$this->lines()]), 0, 3000)))
            ->when($url !== null, fn (SlackMessage $message) => $message->actionsBlock(function (ActionsBlock $block) use ($url, $prompt) {
                $block->button('Open in Spyglass')->url((string) $url);

                if ($prompt !== null) {
                    $block->button('Report for a coding agent')->url($prompt);
                }
            }));
    }

    /**
     * For the other channels, such as `database`.
     *
     * @return array{subject: string, state: string, lines: list<string>, url: ?string, prompt_url: ?string}
     */
    public function toArray(object $notifiable): array
    {
        return ['subject' => $this->subject(), 'state' => $this->kind->value, 'lines' => $this->lines(), 'url' => $this->url(), 'prompt_url' => $this->promptUrl()];
    }
}
