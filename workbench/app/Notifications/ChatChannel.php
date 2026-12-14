<?php

namespace Workbench\App\Notifications;

use Illuminate\Notifications\Notification;
use RuntimeException;

/**
 * A chat channel that fails on request, to show failed sends.
 */
class ChatChannel
{
    public function send(object $notifiable, Notification $notification): void
    {
        if (request()->boolean('fail')) {
            throw new RuntimeException('Chat webhook answered 502');
        }
    }
}
