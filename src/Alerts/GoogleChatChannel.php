<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Support\Str;

/**
 * Posts to a Google Chat space through an incoming webhook, its URL as the route. A webhook cannot edit a message: the
 * resolution is a reply in its thread, which notifies only who follows the thread or every message of the space.
 *
 * @internal
 */
class GoogleChatChannel extends LiveChannel
{
    public function send(mixed $route, AlertNotification $notification): string
    {
        // A thread for each message, not for each key: a reply in an old thread would notify nobody.
        $thread = (string) Str::ulid();
        $this->reply((string) $route, $thread, $notification);

        return $thread;
    }

    public function resolve(mixed $route, string $message, AlertNotification $notification): void
    {
        $this->reply((string) $route, $message, $notification);
    }

    protected function reply(string $url, string $thread, AlertNotification $notification): void
    {
        $widgets = [['textParagraph' => ['text' => implode('<br>', $this->html($notification))]]];
        $buttons = [];

        foreach ($this->links($notification) as $text => $link) {
            $buttons[] = ['text' => $text, 'onClick' => ['openLink' => ['url' => $link]]];
        }

        if ($buttons !== []) {
            $widgets[] = ['buttonList' => ['buttons' => $buttons]];
        }

        // The URL already has the query with its token.
        $this->post("{$url}&messageReplyOption=REPLY_MESSAGE_FALLBACK_TO_NEW_THREAD", [
            'cardsV2' => [['cardId' => 'alert', 'card' => ['sections' => [['widgets' => $widgets]]]]],
            // What a phone notification shows.
            'fallbackText' => $notification->subject(),
            'thread' => ['threadKey' => $thread],
        ]);
    }
}
