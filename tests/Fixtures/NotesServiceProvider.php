<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;
use Keepsuit\Spyglass\Facades\Spyglass;

class NotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Spyglass::module(NotesModule::class, ['retention' => ['entries' => 30], 'tags' => ['deploy', 'rollback']]);
    }
}
