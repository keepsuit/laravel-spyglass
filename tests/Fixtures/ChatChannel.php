<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Illuminate\Notifications\Notification;
use RuntimeException;

class ChatChannel
{
    public static bool $fails = false;

    public function send(object $notifiable, Notification $notification): string
    {
        if (static::$fails) {
            throw new RuntimeException('Chat is down');
        }

        return 'posted';
    }
}
