<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Closure;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Modules\Module;
use Throwable;

/**
 * A custom module with one alert condition, `down`, reporting `$results`, or what it returns when a closure.
 */
class AlertingModule extends Module
{
    /** @var array<string, Alert|false|null>|Closure */
    public static array|Closure $results = [];

    public static bool $confirm = false;

    /** @var list<Condition>|null in place of `down` */
    public static ?array $conditions = null;

    public static ?Throwable $failure = null;

    public static function name(): string
    {
        return 'alerting';
    }

    public function alerts(): array
    {
        throw_if(static::$failure !== null, static::$failure);

        return static::$conditions ?? [new Condition('down', fn (mixed ...$arguments) => static::$results instanceof Closure ? (static::$results)(...$arguments) : static::$results, confirm: static::$confirm)];
    }
}
