<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\Module;

class NamedModule extends Module
{
    public static string $name = 'named';

    public static function name(): string
    {
        return static::$name;
    }
}
