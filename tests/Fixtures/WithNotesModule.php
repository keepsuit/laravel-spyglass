<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

trait WithNotesModule
{
    /**
     * Before Spyglass, as a package whose name sorts first would be.
     */
    protected function getPackageProviders($app): array
    {
        return [NotesServiceProvider::class, NamedModuleServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }
}
