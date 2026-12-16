<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\Exceptions\ExceptionsModule;
use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallsModule;

/**
 * Both modules in one trait: two traits overriding the same hooks cannot be combined.
 */
trait WithExceptionsAndHttpCallsModules
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->enableModule($app, ExceptionsModule::class);
        $this->enableModule($app, HttpCallsModule::class);
    }
}
