<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;
use Keepsuit\Spyglass\Facades\Spyglass;

class NamedModuleServiceProvider extends ServiceProvider
{
    /**
     * In `boot()`, before Spyglass boots: the latest a module can still be registered.
     */
    public function boot(): void
    {
        if (NamedModule::$name !== null) {
            Spyglass::module(NamedModule::class);
        }
    }
}
