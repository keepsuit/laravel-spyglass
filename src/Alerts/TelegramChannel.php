<?php

namespace Keepsuit\Spyglass\Alerts;

use RuntimeException;
use SensitiveParameter;

/**
 * Posts to a chat as a Telegram bot, and edits the message once the alert resolves. The route is the bot's `token` and
 * the `chat` id.
 *
 * @internal
 */
class TelegramChannel extends LiveChannel
{
    public function send(#[SensitiveParameter] mixed $route, AlertNotification $notification): string
    {
        return (string) data_get($this->call('sendMessage', (array) $route, $notification), 'result.message_id');
    }

    public function resolve(#[SensitiveParameter] mixed $route, string $message, AlertNotification $notification): void
    {
        $this->call('editMessageText', (array) $route, $notification, ['message_id' => (int) $message]);
    }

    /**
     * @param  array<string, mixed>  $route
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function call(string $method, #[SensitiveParameter] array $route, AlertNotification $notification, array $payload = []): array
    {
        $buttons = [];

        foreach ($this->links($notification) as $text => $url) {
            $buttons[] = ['text' => $text, 'url' => $url];
        }

        $url = "https://api.telegram.org/bot{$route['token']}/{$method}";
        $payload = [
            ...$payload,
            'chat_id' => $route['chat'],
            'text' => implode("\n", $this->html($notification)),
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];

        try {
            return $this->post($url, [...$payload, 'reply_markup' => ['inline_keyboard' => $buttons === [] ? [] : [$buttons]]]);
        } catch (RuntimeException $e) {
            // Telegram refuses the whole message for a link to `localhost`, as with no `APP_URL`: an alert without
            // buttons beats an alert lost.
            if ($e->getCode() === 400 && str_contains($e->getMessage(), 'button URL')) {
                return $this->post($url, $payload);
            }

            throw $e;
        }
    }
}
