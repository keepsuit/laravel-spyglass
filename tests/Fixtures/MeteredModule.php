<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Closure;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\Module;

/**
 * A custom module named `$name`, exposing the families `$families` returns.
 */
class MeteredModule extends Module
{
    /** @var Closure(): list<Family> */
    public static Closure $families;

    public static string $name = 'metered';

    public static function name(): string
    {
        return static::$name;
    }

    public function metrics(): array
    {
        return (static::$families)();
    }
}
