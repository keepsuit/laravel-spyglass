<?php

namespace Keepsuit\Spyglass\Support;

use Keepsuit\Spyglass\Dashboard\Widget;

/**
 * @internal
 */
final class JobName
{
    /** A namespaced class name, told by its shape: autoloading arbitrary strings may run code. */
    public const string CLASS_NAME = '/^\\\\?[A-Za-z_]\\w*(\\\\[A-Za-z_]\\w*)+$/';

    /**
     * The job class, since a custom `displayName()` may embed ids. Framework wrappers (queued listeners,
     * mailables, notifications, ...) are named after the class they wrap, as their display name is.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function from(array $payload): string
    {
        $class = $payload['data']['commandName'] ?? null;

        return is_string($class) && ! str_starts_with($class, 'Illuminate\\')
            ? $class
            : (string) ($payload['displayName'] ?? $class ?? $payload['job'] ?? 'unknown');
    }

    /**
     * A job by its short class name, the full one on hover.
     *
     * @return array{label: string, url: ?string, title?: string}|null
     */
    public static function link(?string $job, ?string $url = null): ?array
    {
        $short = $job !== null && preg_match(self::CLASS_NAME, $job) ? class_basename($job) : $job;

        return Widget::link($short, $url, $short === $job ? null : $job);
    }
}
