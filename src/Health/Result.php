<?php

namespace Keepsuit\Spyglass\Health;

/**
 * What a `Check` closure returns: its status, a value shown on the Health page, followed by the check's unit when it
 * is a number, and optionally a message.
 *
 * @experimental
 */
final readonly class Result
{
    /**
     * @param  'ok'|'info'|'warning'|'error'  $status
     */
    private function __construct(
        public string $status,
        public mixed $value,
        public ?string $message,
    ) {}

    public static function ok(mixed $value = null, ?string $message = null): self
    {
        return new self('ok', $value, $message);
    }

    public static function info(mixed $value = null, ?string $message = null): self
    {
        return new self('info', $value, $message);
    }

    /**
     * Shown, alerted by no condition and never failing the health endpoint.
     */
    public static function warning(mixed $value = null, ?string $message = null): self
    {
        return new self('warning', $value, $message);
    }

    /**
     * Fails the health endpoint and the `health.error` alert condition.
     */
    public static function error(mixed $value = null, ?string $message = null): self
    {
        return new self('error', $value, $message);
    }
}
