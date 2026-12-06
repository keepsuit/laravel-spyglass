<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

trait WithHooksModule
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('spyglass.modules.'.HooksModule::class, ['enabled' => true]);
        // No session: reads must not depend on one.
        $app['config']->set('spyglass.middleware', []);
    }
}
