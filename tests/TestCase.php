<?php

namespace Keepsuit\Spyglass\Tests;

use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Keepsuit\Spyglass\Http\Controllers\DashboardController;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\SpyglassServiceProvider;
use Keepsuit\Spyglass\Tests\Fixtures\TestModule;
use Orchestra\Testbench\TestCase as Orchestra;

use function Orchestra\Testbench\default_migration_path;

/**
 * Truncation, not `RefreshDatabase`: flushes must run at transaction level 0 as in production, and on a server database
 * they go through a connection of their own, outside the test's transaction. In-memory SQLite is migrated for each test.
 */
class TestCase extends Orchestra
{
    use DatabaseTruncation;

    /**
     * The workbench leaves a .env in the Testbench skeleton that points at its demo database.
     */
    protected $loadEnvironmentVariables = false;

    /** @var list<MessageLogged> */
    public array $spyglassErrors = [];

    /** @var array<string, mixed> */
    protected array $bootConfig = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Storage errors are swallowed, so an unexpected one would otherwise go unnoticed.
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            if (str_starts_with($event->message, 'Spyglass')) {
                $this->spyglassErrors[] = $event;
            }
        });
    }

    protected function tearDown(): void
    {
        $this->assertSame([], array_map(fn (MessageLogged $e) => $e->message, $this->spyglassErrors), 'Unexpected Spyglass errors were logged.');

        $db = $this->app['db'];

        parent::tearDown();

        // Now, not when the cycle collector frees the application: fast tests pile up connections past MySQL's limit.
        foreach ($db->getConnections() as $connection) {
            $connection->disconnect();
        }
    }

    protected function getPackageProviders($app): array
    {
        return [
            SpyglassServiceProvider::class,
        ];
    }

    /**
     * Before the providers register, as an application's config is: a module registered in `register()` writes over it.
     */
    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        // The real build is made by CI on main; the tests never depend on it.
        DashboardController::$dist = __DIR__.'/Fixtures/dist';
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'database.default' => env('DB_CONNECTION', 'testing'),
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cache.default' => 'array',
            'queue.default' => 'database',
            'queue.failed.driver' => 'null',
            // A task every minute would run in every test of the schedule.
            'spyglass.schedule_monitor' => false,
            'spyglass.modules' => [TestModule::class => ['enabled' => true, 'retention' => ['entries' => 7]]],
            ...$this->bootConfig,
        ]);
    }

    /**
     * Drop a Spyglass table for this test only: the next test migrates again.
     */
    public function dropTable(string $table): void
    {
        DB::connection(app(Spyglass::class)->connectionName())->getSchemaBuilder()->drop($table);
        RefreshDatabaseState::$migrated = false;
    }

    protected function beforeTruncatingDatabase(): void
    {
        // Each test gets a new in-memory database.
        if ($this->usesSqliteInMemoryDatabaseConnection()) {
            RefreshDatabaseState::$migrated = false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--path' => [default_migration_path(), __DIR__.'/database/migrations', __DIR__.'/../database/migrations'],
            '--realpath' => true,
        ];
    }

    /**
     * Enable a package module with its default options.
     *
     * @param  class-string<Module>  $class
     */
    protected function enableModule(Application $app, string $class): void
    {
        $key = 'spyglass.modules.'.$class;

        // Options already set, such as boot config, win over the defaults.
        $app['config']->set($key, array_replace_recursive((require __DIR__.'/../config/spyglass.php')['modules'][$class], $app['config']->get($key, [])));
    }

    /**
     * Build a separate application with config that must be in place before the provider boots.
     *
     * @param  array<string, mixed>  $config
     */
    public function bootApplication(array $config): Application
    {
        $this->bootConfig = $config;

        try {
            return $this->createApplication();
        } finally {
            $this->bootConfig = [];
            Container::setInstance($this->app);
            Facade::setFacadeApplication($this->app);
            Facade::clearResolvedInstances();
        }
    }
}
