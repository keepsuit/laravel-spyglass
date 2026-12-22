<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Support\Facades\Http;
use Keepsuit\Spyglass\Support\Text;
use RuntimeException;
use Throwable;

/**
 * A chat that marks the message of an alert as resolved, in place of a new notification. An immediate alert goes to it
 * instead of the mail.
 *
 * @internal
 */
abstract class LiveChannel
{
    protected const array CHANNELS = ['telegram' => TelegramChannel::class, 'google_chat' => GoogleChatChannel::class];

    /**
     * Null for a Laravel notification channel.
     */
    public static function find(string $channel): ?self
    {
        $class = self::CHANNELS[$channel] ?? null;

        return $class === null ? null : new $class;
    }

    /**
     * @return string what `resolve()` finds the message by
     */
    abstract public function send(mixed $route, AlertNotification $notification): string;

    abstract public function resolve(mixed $route, string $message, AlertNotification $notification): void;

    /**
     * The message as lines of HTML, in the tags both chats support.
     *
     * @return list<string>
     */
    protected function html(AlertNotification $notification): array
    {
        return [
            ($notification->kind === NotificationKind::Resolved ? '✅' : '🔴').' <b>'.e($notification->subject()).'</b>',
            ...array_map(e(...), $notification->lines()),
            '<i>'.e($notification->condition.' · '.app()->environment()).'</i>',
        ];
    }

    /**
     * @return array<string, string> URLs by label
     */
    protected function links(AlertNotification $notification): array
    {
        return array_filter([
            'Open in Spyglass' => $notification->url(),
            'Mute' => $notification->kind === NotificationKind::Resolved ? null : $notification->alertsUrl(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws RuntimeException with the status as its code
     */
    protected function post(string $url, array $payload): array
    {
        try {
            $response = Http::connectTimeout(5)->timeout(10)->post($url, $payload);
        } catch (Throwable $e) {
            // Its message holds the URL, and the URL the token: neither may reach the logs.
            throw new RuntimeException('No answer: '.preg_replace('#https?://\S+#', '[url]', $e->getMessage()));
        }

        $body = (array) $response->json();

        if ($response->failed()) {
            throw new RuntimeException("Answered {$response->status()}: ".Text::firstLine(data_get($body, 'description') ?? data_get($body, 'error.message')), $response->status());
        }

        return $body;
    }
}
