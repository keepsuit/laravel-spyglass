<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Carbon\CarbonInterface;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Status\Summary;
use RuntimeException;

class BrokenModule extends Module
{
    public static bool $unbuildable = false;

    public static int $built = 0;

    public static bool $disablesItself = false;

    public function __construct()
    {
        static::$built++;

        if (static::$unbuildable) {
            throw new RuntimeException('Cannot build');
        }
    }

    public static function name(): string
    {
        return 'broken';
    }

    public static function label(): string
    {
        return 'Broken module';
    }

    public function boot(): void
    {
        throw new RuntimeException('Broken boot');
    }

    public function overview(): array
    {
        if (static::$disablesItself) {
            config()->set('spyglass.modules.'.static::class.'.enabled', false);
        }

        throw new RuntimeException('Broken overview');
    }

    public function status(CarbonInterface $since): ?Summary
    {
        throw new RuntimeException('Broken status');
    }

    public function alerts(): array
    {
        throw new RuntimeException('Broken alerts');
    }

    public function metrics(): array
    {
        throw new RuntimeException('Broken metrics');
    }

    public function healthChecks(): array
    {
        throw new RuntimeException('Broken health checks');
    }

    public function prunable(): array
    {
        throw new RuntimeException('Broken prune');
    }
}
