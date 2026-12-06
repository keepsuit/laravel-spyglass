<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;
use Keepsuit\Spyglass\Facades\Spyglass;

class NotesServiceProvider extends ServiceProvider
{
    /** The retention this provider read in `boot()`. */
    public static mixed $retentionAtBoot = null;

    public function register(): void
    {
        Spyglass::module(NotesModule::class, ['retention' => ['entries' => 30], 'tags' => ['deploy', 'rollback']]);
    }

    public function boot(): void
    {
        static::$retentionAtBoot = NotesModule::config('retention.entries');
    }
}
