<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Modules\Module;
use Throwable;

/**
 * A custom module with one alert condition, `down`, reporting `$results`.
 */
class AlertingModule extends Module
{
    /** @var array<string, Alert|false> */
    public static array $results = [];

    public static bool $confirm = false;

    public static bool $declared = true;

    public static ?Throwable $failure = null;

    public static function name(): string
    {
        return 'alerting';
    }

    public function alerts(): array
    {
        throw_if(static::$failure !== null, static::$failure);

        return static::$declared ? [new Condition('down', fn () => static::$results, confirm: static::$confirm)] : [];
    }
}
