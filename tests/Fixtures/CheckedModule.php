<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Closure;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Modules\Module;

/**
 * A custom module named `$name`, with the health checks `$checks` returns.
 */
class CheckedModule extends Module
{
    /** @var Closure(): list<Check> */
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
