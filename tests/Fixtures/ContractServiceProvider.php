<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;
use Keepsuit\Spyglass\Facades\Spyglass;

class ContractServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Spyglass::module(ContractModule::class, defaults: ['retention' => ['entries' => 30]]);
    }
}
