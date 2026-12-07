<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Closure;
use Keepsuit\Spyglass\Modules\Module;

/**
 * A custom module named `$name`, with the health checks `$checks` returns.
 */
class CheckedModule extends Module
{
    /** @var Closure(): array<string, array{string, Closure(): array{0: 'ok'|'info'|'warning'|'error', 1: mixed, 2?: ?string}}> */
    public static Closure $checks;

    public static string $name = 'checked';

    public static function name(): string
    {
        return static::$name;
    }

    public function healthChecks(): array
    {
        return (static::$checks)();
    }
}
