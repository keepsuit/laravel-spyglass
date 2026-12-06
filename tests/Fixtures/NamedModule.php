<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\Module;

class NamedModule extends Module
{
    /** Registered by `NamedModuleServiceProvider` when set. */
    public static ?string $name = null;

    public static function name(): string
    {
        return static::$name ?? 'named';
    }
}
