<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

/**
 * Two traits overriding the same hooks cannot be combined.
 */
trait WithNotificationsAndRequestTracesModules
{
    use WithNotificationsModule {
        WithNotificationsModule::defineEnvironment as defineNotificationsEnvironment;
    }
    use WithRequestTracesModule {
        WithRequestTracesModule::defineEnvironment as defineRequestTracesEnvironment;
    }

    protected function defineEnvironment($app): void
    {
        $this->defineRequestTracesEnvironment($app);
        $this->defineNotificationsEnvironment($app);
    }
}
