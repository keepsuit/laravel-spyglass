<?php

namespace Keepsuit\Spyglass\Support;

use Illuminate\Support\Str;

use function Illuminate\Support\enum_value;

/**
 * @internal
 */
final class QueueName
{
    /**
     * The same queue name when queued and in the worker. SQS workers report the queue URL.
     */
    public static function of(string $connection, mixed $queue): string
    {
        $queue = (string) (enum_value($queue) ?? config("queue.connections.{$connection}.queue") ?? 'default');

        return filter_var($queue, FILTER_VALIDATE_URL) === false ? $queue : Str::afterLast(rtrim($queue, '/'), '/');
    }
}
