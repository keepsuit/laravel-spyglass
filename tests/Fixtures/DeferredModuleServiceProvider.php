<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider;
use Keepsuit\Spyglass\Facades\Spyglass;

class DeferredModuleServiceProvider extends ServiceProvider implements DeferrableProvider
{
    public function register(): void
    {
        Spyglass::module(NamedModule::class);
    }

    public function provides(): array
    {
        return ['named'];
    }
}
