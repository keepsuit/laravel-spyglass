<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;

trait WithScheduledMonitor
{
    protected function defineEnvironment($app): void
    {
        $this->enableModule($app, ScheduleModule::class);
        // Read when the provider boots.
        $app['config']->set('spyglass.schedule_monitor', 5);
        $app['config']->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
    }
}
