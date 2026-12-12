<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallsModule;

trait WithHttpCallsModule
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->enableModule($app, HttpCallsModule::class);
    }
}
