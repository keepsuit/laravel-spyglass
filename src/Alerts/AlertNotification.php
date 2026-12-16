<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Slack\BlockKit\Blocks\ActionsBlock;
use Illuminate\Notifications\Slack\BlockKit\Blocks\SectionBlock;
use Illuminate\Notifications\Slack\SlackMessage;
use Illuminate\Support\Facades\Route;

/**
 * Sent right away, never queued: an alert for a stuck queue must not wait in it. Never a trace or a context:
 * alerts end up in mailboxes and chats.
 *
 * @internal
 *
 * @phpstan-import-type StoredAlert from Monitor
 */
class AlertNotification extends Notification
{
    /**
     * @param  StoredAlert  $alert
     */
    public function __construct(public readonly array $alert, public readonly NotificationKind $kind) {}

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
     * Details of the failure. None once resolved: they describe the failure.
     *
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->kind === NotificationKind::Resolved ? [] : $this->alert['lines'];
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
        return $this->kind === NotificationKind::Resolved || $this->alert['prompt'] === null || ! Route::has('spyglass.index')
            ? null
            : rtrim(route('spyglass.index'), '/').'/api/'.$this->alert['prompt'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject())->greeting($this->subject())->lines($this->lines());

        if (($prompt = $this->promptUrl()) !== null) {
            $mail->line('Report for a coding agent: '.$prompt);
        }

        if (($url = $this->url()) !== null) {
            $mail->action('Open in Spyglass', $url);
        }

        return $this->kind === NotificationKind::Resolved ? $mail->success() : $mail->error();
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
