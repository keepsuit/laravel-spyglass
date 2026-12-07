<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;

/**
 * Every shipped module, with both endpoints enabled behind a token before the routes are registered.
 */
trait WithMonitoringEndpoints
{
    use WithAllModules {
        WithAllModules::defineEnvironment as defineAllModulesEnvironment;
    }

    protected function defineEnvironment($app): void
    {
        $this->defineAllModulesEnvironment($app);

        $this->enableModule($app, QueueModule::class);
        $this->enableModule($app, HealthModule::class);

        $app['config']->set([
            'spyglass.metrics.enabled' => true,
            'spyglass.metrics.token' => 'metrics-secret',
            'spyglass.health.enabled' => true,
            'spyglass.health.token' => 'health-secret',
            // Only the checks a test breaks.
            'spyglass.modules.'.HealthModule::class.'.connections' => [],
            'spyglass.modules.'.HealthModule::class.'.cache_stores' => [],
            // Boot config wins, as in `TestCase`.
            ...$this->bootConfig,
        ]);
    }
}
