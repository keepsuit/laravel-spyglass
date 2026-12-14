<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\RequestTraces\RequestTracesModule;

/**
 * With the exceptions and logs modules, whose entries link to the request trace.
 */
trait WithRequestTracesModule
{
    use WithExceptionsAndLogsModules {
        WithExceptionsAndLogsModules::defineEnvironment as defineExceptionsAndLogsEnvironment;
    }

    protected function defineEnvironment($app): void
    {
        $this->defineExceptionsAndLogsEnvironment($app);

        $app['config']->set('spyglass.modules.'.RequestTracesModule::class.'.enabled', true);
        $this->enableModule($app, RequestTracesModule::class);
    }
}
