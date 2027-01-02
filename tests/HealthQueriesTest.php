<?php

use Composer\InstalledVersions;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Tests\Fixtures\CheckedModule;
use Keepsuit\Spyglass\Tests\Fixtures\WithQueueModule;

uses(WithQueueModule::class);

beforeEach(fn () => $this->enableModule($this->app, HealthModule::class));

/**
 * @return array<string, array{key: string, label: string, status: string, value: mixed, message: ?string}>
 */
function healthChecks(?HealthQueries $health = null): array
{
    return collect(($health ?? app(HealthQueries::class))->checks())->keyBy('key')->all();
}

/**
 * @return array<string, array{key: string, label: string, status: string, value: mixed, message: ?string}>
 */
function healthChecksOf(string $prefix): array
{
    return array_filter(healthChecks(), fn (array $check) => str_starts_with($check['key'], $prefix.':'));
}

/**
 * A server that accepts connections into the kernel backlog and never answers. Keep the resource referenced.
 *
 * @return array{resource, int}
 */
function stallingServer(): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0');

    return [$server, (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1)];
}

function stallingPgsql(int $port): array
{
    return ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => $port, 'database' => 'x', 'username' => 'x', 'password' => 'x'];
}

it('reports the environment, debug mode and versions first', function () {
    config(['app.debug' => false]);

    $checks = app(HealthQueries::class)->checks();

    expect(array_column(array_slice($checks, 0, 5), 'key'))->toBe(['environment', 'debug', 'php', 'laravel', 'package:keepsuit/laravel-spyglass'])
        ->and($checks[0])->toMatchArray(['status' => 'info', 'value' => 'testing'])
        ->and($checks[1])->toMatchArray(['status' => 'ok', 'value' => false])
        ->and($checks[2]['value'])->toBe(PHP_VERSION)
        ->and($checks[3]['value'])->toBe(app()->version())
        ->and($checks[4]['label'])->toBe('Spyglass');
});

it('flags debug mode only in production', function (string $environment, string $status) {
    config(['app.debug' => true]);
    app()['env'] = $environment;
    $check = healthChecks()['debug'];
    // Rolling back migrations asks for confirmation in production.
    app()['env'] = 'testing';

    expect($check)->toMatchArray(['status' => $status, 'value' => true]);
})->with([
    ['production', 'error'],
    ['staging', 'info'],
]);

it('shows the application version and installed packages only when known', function () {
    expect(healthChecks())->not->toHaveKey('version');

    config([
        moduleKey('health').'.app_version' => 'v1.4.0',
        moduleKey('health').'.packages' => ['Framework' => 'laravel/framework', 'Missing' => 'keepsuit/not-installed'],
    ]);

    $checks = healthChecks();

    expect($checks['version'])->toMatchArray(['label' => 'Application version', 'status' => 'info', 'value' => 'v1.4.0'])
        ->and($checks['package:laravel/framework']['label'])->toBe('Framework')
        ->and($checks)->not->toHaveKey('package:keepsuit/not-installed')
        ->and($checks)->not->toHaveKey('package:keepsuit/laravel-spyglass');
});

it('shows the commit of a package installed from a branch, and a tagged version as it is', function () {
    $installed = InstalledVersions::getRawData();
    $package = fn (string $version, ?string $reference) => ['pretty_version' => $version, 'version' => $version, 'reference' => $reference, 'type' => 'library', 'install_path' => __DIR__, 'aliases' => [], 'dev_requirement' => false];
    InstalledVersions::reload([...$installed, 'versions' => [
        ...$installed['versions'],
        'acme/branch' => $package('dev-main', '563d6b3f0a1e2b9c4d5e6f708192a3b4c5d6e7f8'),
        'acme/tagged' => $package('2.1.0', '0123456789abcdef0123456789abcdef01234567'),
        'acme/unknown' => $package('dev-main', null),
    ]]);
    config([moduleKey('health').'.packages' => ['Branch' => 'acme/branch', 'Tagged' => 'acme/tagged', 'Unknown' => 'acme/unknown']]);

    try {
        $checks = healthChecks();
    } finally {
        InstalledVersions::reload($installed);
    }

    expect($checks['package:acme/branch']['value'])->toBe('dev-main (563d6b3)')
        ->and($checks['package:acme/tagged']['value'])->toBe('2.1.0')
        ->and($checks['package:acme/unknown']['value'])->toBe('dev-main');
});

it('checks the default database once when Spyglass stores to a copy of it', function () {
    $checks = healthChecksOf('database');
    $check = $checks['database:'.config('database.default')];

    expect($checks)->toHaveCount(1)
        ->and($check)->toMatchArray(['status' => 'ok', 'message' => null])
        ->and($check['value'])->toBeFloat()
        ->and(DB::getConnections())->not->toHaveKey('spyglass-health')
        ->and(config('database.connections'))->not->toHaveKey('spyglass-health');
});

it('checks once two connections to the same server', function () {
    config(['database.connections.copy' => config('database.connections.'.config('database.default'))]);
    app()->instance(Spyglass::class, new Spyglass(connection: 'copy', cacheStore: 'array'));

    expect(array_keys(healthChecksOf('database')))->toBe(['database:'.config('database.default')]);
});

it('checks once a connection configured as a bare string and its copy', function () {
    config([
        'database.connections.original' => 'sqlite:///:memory:',
        'database.connections.copy' => ['url' => 'sqlite:///:memory:', 'options' => [PDO::ATTR_TIMEOUT => 2]],
        moduleKey('health').'.connections' => ['copy', 'original'],
    ]);

    expect(array_keys(healthChecksOf('database')))->toBe(['database:copy']);
});

it('reports a storage connection that is not configured as a failed check', function () {
    config([moduleKey('health').'.packages' => null]);
    app()->instance(Spyglass::class, new Spyglass(connection: 'missing', cacheStore: 'array'));

    expect(healthChecks()['database:missing']['status'])->toBe('error');
});

it('checks the configured connections and cache stores', function () {
    config([
        'database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'cache.stores.second' => ['driver' => 'array'],
        moduleKey('health').'.connections' => ['other', 'unknown'],
        moduleKey('health').'.cache_stores' => ['second'],
    ]);

    $checks = healthChecks();

    expect(array_keys(healthChecksOf('database')))->toBe(['database:other', 'database:unknown'])
        ->and($checks['database:other']['status'])->toBe('ok')
        ->and($checks['database:unknown'])->toMatchArray(['status' => 'error', 'message' => 'InvalidArgumentException: Database connection [unknown] is not configured.'])
        ->and(array_keys(healthChecksOf('cache')))->toBe(['cache:second'])
        ->and($checks['cache:second']['status'])->toBe('ok');
});

it('checks a connection configured with a url', function (array|string $connection) {
    config([
        'database.connections.url' => $connection,
        moduleKey('health').'.connections' => ['url'],
    ]);

    expect(healthChecks()['database:url'])->toMatchArray(['status' => 'ok', 'message' => null]);
})->with([
    'as a string' => 'sqlite:///:memory:',
    'over the other options' => [['driver' => 'sqlite', 'url' => 'sqlite:///:memory:', 'database' => '/missing/database.sqlite']],
]);

it('reports a database error with its SQLSTATE and driver code only', function () {
    config([
        'database.connections.down' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'secret-user', 'password' => 'x'],
        moduleKey('health').'.connections' => ['down'],
    ]);

    $check = healthChecks()['database:down'];

    expect($check['status'])->toBe('error')
        ->and($check['message'])->toBe('PDOException: SQLSTATE[HY000] 2002');
})->skip(! extension_loaded('pdo_mysql'), 'pdo_mysql is not installed.');

it('gives up on a database server that does not answer after the timeout', function (string $driver) {
    [$server, $port] = stallingServer();
    config([
        'database.connections.stalled' => ['driver' => $driver, 'host' => '127.0.0.1', 'port' => $port, 'database' => 'x', 'username' => 'x', 'password' => 'x'],
        moduleKey('health').'.connections' => ['stalled'],
    ]);

    $start = microtime(true);
    $check = healthChecks()['database:stalled'];

    // MySQL: Laravel retries the connect once as a lost connection.
    expect($check['status'])->toBe('error')
        ->and(microtime(true) - $start)->toBeGreaterThan(1.5)->toBeLessThan($driver === 'mysql' ? 5 : 3);
})->with([
    'pgsql' => fn () => extension_loaded('pdo_pgsql') ? 'pgsql' : test()->markTestSkipped('pdo_pgsql is not installed.'),
    'mysql' => fn () => extension_loaded('pdo_mysql') ? 'mysql' : test()->markTestSkipped('pdo_mysql is not installed.'),
]);

it('gives up on a redis cache that does not answer after the timeout', function () {
    [$server, $port] = stallingServer();
    config([
        'database.redis.stalled' => ['host' => '127.0.0.1', 'port' => $port],
        'database.redis.client' => 'phpredis',
        'cache.stores.stalled' => ['driver' => 'redis', 'connection' => 'stalled'],
        moduleKey('health').'.cache_stores' => ['stalled'],
    ]);

    $start = microtime(true);
    $check = healthChecks()['cache:stalled'];

    // From 13.50 Laravel retries the write once as a lost connection.
    expect($check['status'])->toBe('error')
        ->and(microtime(true) - $start)->toBeGreaterThan(1.5)->toBeLessThan(5);
})->skip(! extension_loaded('redis'), 'phpredis is not installed.');

it('skips the database cache once a database check failed, not the module checks', function () {
    config([
        'database.connections.down' => ['driver' => 'sqlite', 'database' => '/nonexistent/spyglass.sqlite', 'prefix' => ''],
        'cache.stores.db' => ['driver' => 'database', 'table' => 'cache'],
        moduleKey('health').'.connections' => ['down'],
        moduleKey('health').'.cache_stores' => ['db', 'array'],
    ]);

    $checks = healthChecks();

    expect($checks['database:down']['status'])->toBe('error')
        ->and($checks['cache:db'])->toMatchArray(['status' => 'warning', 'message' => 'Skipped: a database check failed.'])
        ->and($checks['cache:array']['status'])->toBe('ok')
        ->and($checks['queue:database:default']['status'])->toBe('ok');
});

it('checks the default cache store with a real round trip, without leaving the key behind', function () {
    $checks = healthChecksOf('cache');

    expect($checks)->toHaveCount(1)
        ->and($checks['cache:array']['status'])->toBe('ok')
        ->and(cache()->store('array')->getStore())->toEqual(new ArrayStore);
});

it('reports a cache error without the query bindings', function () {
    config([
        'cache.stores.broken' => ['driver' => 'database', 'table' => 'missing_cache', 'connection' => config('database.default')],
        moduleKey('health').'.cache_stores' => ['broken'],
    ]);

    $check = healthChecks()['cache:broken'];

    expect($check['status'])->toBe('error')
        ->and($check['message'])->toStartWith('Illuminate\Database\QueryException: SQLSTATE[')
        ->and($check['message'])->not->toContain('spyglass:health:');
});

it('reports the pending jobs of the default queue when the storage does not answer', function () {
    config([
        'database.connections.down' => ['driver' => 'sqlite', 'database' => '/nonexistent/spyglass.sqlite', 'prefix' => ''],
        moduleKey('health').'.connections' => ['down'],
    ]);
    Queue::connection('database')->pushRaw('{}');

    expect(healthChecksOf('queue'))->toBe([
        'queue:database:default' => ['key' => 'queue:database:default', 'label' => 'Queue database / default', 'status' => 'ok', 'value' => 1, 'message' => null, 'unit' => 'pending'],
    ]);
});

it('checks no queue without the queue module', function () {
    config([moduleKey('queue').'.enabled' => false]);

    expect(healthChecksOf('queue'))->toBe([]);
});

it('reads the queue list from the storage only once it answered', function (?array $connections, ?string $storage, bool $reads) {
    config([
        'database.connections.down' => ['driver' => 'sqlite', 'database' => '/nonexistent/spyglass.sqlite', 'prefix' => ''],
        moduleKey('health').'.connections' => $connections,
    ]);
    $queues = Mockery::mock(QueueQueries::class);
    $queues->shouldReceive('queues')->times($reads ? 1 : 0)->andReturn(collect());
    app()->instance(QueueQueries::class, $queues);

    if ($storage !== null) {
        app()->instance(Spyglass::class, new Spyglass(connection: $storage, cacheStore: 'array'));
    }

    $checks = healthChecks();

    expect($checks)->toHaveKey('queue:database:default')
        ->and(array_filter($checks, fn (array $check) => str_starts_with($check['key'], 'database:')))->when($connections === [], fn ($checks) => $checks->toBe([]));
})->with([
    'answered' => [null, null, true],
    'failed' => [null, 'down', false],
    'left out of the checked connections, answering' => [[], null, true],
    'left out of the checked connections, not answering' => [[], 'down', false],
    'left out of the checked connections, after a failed database check' => [['down'], null, false],
]);

it('restores the storage state after the checks, so the buffer still stores', function () {
    config([
        'database.connections.down' => ['driver' => 'sqlite', 'database' => '/nonexistent/spyglass.sqlite', 'prefix' => ''],
        moduleKey('health').'.connections' => ['down'],
    ]);

    healthChecks();
    $spyglass = app(Spyglass::class);
    $available = $spyglass->storageAvailable();
    $spyglass->upsert(Buckets::TABLE, ['kind' => 'queue:queued', 'bucket' => '2026-01-01 00:00:00', 'tag' => 'database:after', 'subject' => 'A', 'scope' => ''], increment: ['count' => 1]);
    $spyglass->flush();

    expect($available)->toBeTrue()
        ->and(DB::table(Buckets::TABLE)->where('tag', 'database:after')->exists())->toBeTrue();
});

describe('custom modules', function () {
    beforeEach(function () {
        config(['spyglass.modules.'.CheckedModule::class => ['enabled' => true]]);
        CheckedModule::$checks = fn () => [];
    });

    it('runs their checks after the built-in ones, keyed by module', function () {
        CheckedModule::$checks = fn () => [
            new Check('payments', 'Payments', fn () => Result::error(3, 'Gateway down.'), 'retries'),
            new Check('cache:array', 'Not a cache', fn () => Result::ok()),
        ];

        $checks = app(HealthQueries::class)->checks();
        $keys = array_column($checks, 'key');

        expect(array_slice($keys, -2))->toBe(['checked:payments', 'checked:cache:array'])
            ->and(array_search('checked:payments', $keys, true))->toBeGreaterThan(array_search('queue:database:default', $keys, true))
            ->and(healthChecks()['checked:payments'])->toBe(['key' => 'checked:payments', 'label' => 'Payments', 'status' => 'error', 'value' => 3, 'message' => 'Gateway down.', 'unit' => 'retries']);
    });

    it('reports a check that throws as an error, and a module whose checks cannot be listed', function () {
        CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => throw new RuntimeException('Gateway down'))];

        expect(healthChecks()['checked:payments'])->toMatchArray(['status' => 'error', 'message' => 'RuntimeException: Gateway down']);

        // The `[status, value, message]` array of 0.4 must not read as healthy.
        CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => ['ok', null])];

        expect(healthChecks()['checked:payments'])->toMatchArray(['status' => 'error', 'message' => 'UnexpectedValueException: A health check must return a Keepsuit\\Spyglass\\Health\\Result.']);

        CheckedModule::$checks = fn () => throw new RuntimeException('No list');

        expect(healthChecks()['checked'])->toMatchArray(['label' => 'Checked', 'status' => 'error', 'message' => 'RuntimeException: No list']);
    });

    it('skips their checks once the time budget is exhausted', function () {
        $ran = false;
        CheckedModule::$checks = fn () => [new Check('payments', 'Payments', function () use (&$ran) {
            $ran = true;

            return Result::ok();
        })];
        $health = new class(app(Spyglass::class)) extends HealthQueries
        {
            protected const int BUDGET = 0;
        };

        expect(healthChecks($health)['checked:payments'])->toMatchArray(['status' => 'warning', 'message' => 'Skipped: time budget exhausted.'])
            ->and($ran)->toBeFalse();
    });

    it('keeps the first of two checks with the same key', function () {
        CheckedModule::$name = 'package';
        CheckedModule::$checks = fn () => [new Check('keepsuit/laravel-spyglass', 'Not a package', fn () => Result::error())];

        try {
            $checks = app(HealthQueries::class)->checks();
        } finally {
            CheckedModule::$name = 'checked';
        }

        expect(array_count_values(array_column($checks, 'key')))->each->toBe(1)
            ->and(collect($checks)->firstWhere('key', 'package:keepsuit/laravel-spyglass')['status'])->toBe('info');
    });
});

it('reports the queues seen by the queue module', function () {
    insertQueueAggregates([
        ['bucket' => now('UTC')->format('Y-m-d H:i:s'), 'connection' => 'database', 'queue' => 'emails', 'job' => 'A'],
        ['bucket' => now('UTC')->subDays(2)->format('Y-m-d H:i:s'), 'connection' => 'database', 'queue' => 'old', 'job' => 'A'],
    ]);
    Queue::connection('database')->pushRaw('{}', 'emails');

    expect(array_keys(healthChecksOf('queue')))->toBe(['queue:database:emails'])
        ->and(healthChecks()['queue:database:emails']['value'])->toBe(1);
});

it('does not count a queue or a cache that stores nothing, and reports a backend that fails', function () {
    config(['queue.default' => 'sync', 'cache.stores.none' => ['driver' => 'null'], moduleKey('health').'.cache_stores' => ['none']]);

    expect(healthChecks()['queue:sync:default'])->toMatchArray(['status' => 'info', 'value' => null])
        ->and(healthChecks()['cache:none'])->toMatchArray(['status' => 'info', 'value' => null]);

    config([
        'queue.connections.broken' => ['driver' => 'database', 'table' => 'missing_jobs', 'queue' => 'default'],
        'queue.default' => 'broken',
    ]);

    expect(healthChecks()['queue:broken:default'])->toMatchArray(['status' => 'error'])
        ->and(healthChecks()['queue:broken:default']['message'])->toStartWith('Illuminate\Database\QueryException: SQLSTATE[');
});

it('skips the checks left when the time budget is exhausted, never the environment', function () {
    $health = new class(app(Spyglass::class)) extends HealthQueries
    {
        protected const int BUDGET = 0;
    };

    $checks = healthChecks($health);

    expect($checks['php']['status'])->toBe('info')
        ->and($checks['database:'.config('database.default')])->toMatchArray(['status' => 'warning', 'message' => 'Skipped: time budget exhausted.'])
        ->and($checks['cache:array']['status'])->toBe('warning')
        ->and($checks['queue:database:default']['status'])->toBe('warning');
});

it('does not read the queue list from a storage that does not answer', function () {
    [$server, $port] = stallingServer();
    config(['database.connections.stalled' => stallingPgsql($port)]);
    app()->instance(Spyglass::class, new Spyglass(connection: 'stalled', cacheStore: 'array'));

    $start = microtime(true);
    $checks = healthChecks();

    expect($checks['database:stalled']['status'])->toBe('error')
        ->and($checks)->toHaveKey('queue:database:default')
        ->and(microtime(true) - $start)->toBeLessThan(3);
})->skip(! extension_loaded('pdo_pgsql'), 'pdo_pgsql is not installed.');

it('probes a storage left out of the checked connections within the connect timeout', function () {
    [$server, $port] = stallingServer();
    config([
        'database.connections.stalled' => stallingPgsql($port),
        moduleKey('health').'.connections' => [config('database.default')],
    ]);
    $queues = Mockery::mock(QueueQueries::class);
    $queues->shouldNotReceive('queues');
    app()->instance(QueueQueries::class, $queues);
    app()->instance(Spyglass::class, new Spyglass(connection: 'stalled', cacheStore: 'array'));

    $start = microtime(true);
    $checks = healthChecks();

    expect($checks)->toHaveKey('queue:database:default')
        ->not->toHaveKey('database:stalled')
        ->and(microtime(true) - $start)->toBeLessThan(4);
})->skip(! extension_loaded('pdo_pgsql'), 'pdo_pgsql is not installed.');

it('restores the socket timeouts', function () {
    $previous = [ini_set('default_socket_timeout', '45'), ini_set('mysqlnd.net_read_timeout', '46')];

    app(HealthQueries::class)->checks();

    expect(ini_get('default_socket_timeout'))->toBe('45')
        ->and(ini_get('mysqlnd.net_read_timeout'))->toBe('46');

    ini_set('default_socket_timeout', (string) $previous[0]);
    ini_set('mysqlnd.net_read_timeout', (string) $previous[1]);
});
