<?php

namespace Keepsuit\Spyglass\Modules\Notifications;

use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Events\NotificationSkipped;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Http\Controllers\NotificationsController;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\EntryCap;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;

/**
 * @internal
 */
class NotificationsModule extends Module
{
    public const string ENTRIES = Sources::ENTRIES;

    public const string KIND = 'notifications';

    public const array OUTCOMES = ['sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'Skipped'];

    public const array TONES = ['sent' => 'ok', 'failed' => 'error', 'skipped' => 'info'];

    /** Flags of the stored body, which the channel and recipient filters match. */
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public const string NOTE = 'Recorded sends: at most 100 per request, job, scheduled task or minute. The counts include the others.';

    public static function name(): string
    {
        return self::KIND;
    }

    public function boot(): void
    {
        $recorder = new SendRecorder;

        Event::listen(MessageSent::class, $recorder->messageSent(...));
        Event::listen(NotificationSending::class, $recorder->notificationSending(...));
        Event::listen(NotificationSent::class, $recorder->notificationSent(...));
        Event::listen(NotificationFailed::class, $recorder->notificationFailed(...));
        Event::listen(NotificationSkipped::class, $recorder->notificationSkipped(...));
        EntryCap::onLifecycle($recorder->restart(...));
    }

    /**
     * The key of the sends of a class, '' for mails sent without a mailable.
     */
    public static function signature(?string $class): string
    {
        return sha1($class ?? '');
    }

    public function prunable(): array
    {
        return [
            self::ENTRIES => ['column' => 'recorded_at', 'retention' => 'sends', 'kind' => self::KIND],
            Buckets::TABLE => ['column' => 'bucket', 'retention' => 'sends', 'kind' => self::KIND],
        ];
    }

    public function routes(): void
    {
        Route::get('/', [NotificationsController::class, 'index']);
        Route::get('{id}', [NotificationsController::class, 'show'])->whereNumber('id')->name('show');
    }

    /**
     * A send with the fields of its stored body, its recipients joined.
     *
     * @param  object|array<string, mixed>  $send  as `NotificationQueries::sends()`
     * @return array<string, mixed>
     */
    public static function row(object|array $send): array
    {
        $send = (array) $send;
        $body = json_decode((string) ($send['body'] ?? ''), true);
        $body = is_array($body) ? $body : [];
        $recipients = array_filter((array) ($body['recipients'] ?? []), is_string(...));

        return [
            ...array_diff_key($send, ['body' => true]),
            'class' => is_string($body['class'] ?? null) ? $body['class'] : null,
            'channel' => is_string($body['channel'] ?? null) ? $body['channel'] : null,
            'subject' => is_string($body['subject'] ?? null) ? $body['subject'] : null,
            'recipients' => $recipients === [] ? null : implode(', ', $recipients),
            'notifiable' => is_string($body['notifiable'] ?? null) ? $body['notifiable'] : null,
            'mailer' => is_string($body['mailer'] ?? null) ? $body['mailer'] : null,
            'exception' => is_string($body['exception']['class'] ?? null) ? $body['exception']['class'] : null,
            'fingerprint' => is_string($body['exception']['fingerprint'] ?? null) ? $body['exception']['fingerprint'] : null,
        ];
    }

    /**
     * A send, with its scope label, as an agent report lists it: never its recipients, which stay on the dashboard.
     *
     * @param  array<string, mixed>  $send  as `NotificationQueries::sends()`, or `row()`
     * @return array<string, mixed>
     */
    public static function reportItem(array $send): array
    {
        $send = isset($send['channel']) ? $send : self::row($send);

        return [
            'id' => (int) $send['id'],
            'recorded_at' => Text::iso($send['recorded_at']),
            'outcome' => $send['outcome'],
            'class' => $send['class'],
            'channel' => $send['channel'],
            'subject' => $send['subject'],
            'notifiable' => $send['notifiable'],
            'mailer' => $send['mailer'],
            'exception' => $send['exception'],
            'fingerprint' => $send['fingerprint'],
            'source_type' => $send['source_type'],
            'source' => $send['source'],
            'scope' => $send['scope'],
            'scope_label' => $send['scope_label'] ?? null,
        ];
    }
}
