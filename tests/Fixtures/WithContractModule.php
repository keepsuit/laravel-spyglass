<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

/**
 * The contract module, with the metrics endpoint open before the routes are registered.
 */
trait WithContractModule
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ContractServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('spyglass.monitoring.metrics.enabled', true);
    }
}
