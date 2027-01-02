<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Facades\Spyglass;

$sharesApplicationConnection = fn () => DB::getDriverName() === 'sqlite';

it('flushes outside any transaction, as in production', function () {
    expect(Spyglass::connection()->transactionLevel())->toBe(0);
});

it('keeps entries when the application transaction rolls back', function () {
    try {
        DB::transaction(function () {
            Spyglass::insert('spyglass_test_entries', ['name' => 'a']);
            Spyglass::flush();

            throw new RuntimeException('Rollback');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('spyglass_test_entries')->pluck('name')->all())->toBe(['a']);
})->skip($sharesApplicationConnection, 'SQLite storage shares the application connection');

it('opens the storage connection only when there is something to store', function () {
    // The first test of a process migrates the schema through this connection in setUp.
    DB::purge('spyglass');

    Route::get('/idle', fn () => 'ok');
    Route::get('/record', function () {
        Spyglass::insert('spyglass_test_entries', ['name' => 'a']);

        return 'ok';
    });

    $this->get('/idle')->assertOk();

    expect(DB::getConnections())->not->toHaveKey('spyglass');

    $this->get('/record')->assertOk();

    expect(DB::getConnections())->toHaveKey('spyglass');
})->skip($sharesApplicationConnection, 'SQLite storage shares the application connection');

it('keeps the application working when the storage server is unreachable', function () {
    $name = Spyglass::connection()->getName();
    $config = config("database.connections.{$name}");
    $pdo = Spyglass::connection()->getPdo();

    // A closed local port refuses at once; SQLite fails on the missing file.
    config()->set("database.connections.{$name}", ['host' => '127.0.0.1', 'port' => 1, 'database' => '/nonexistent/spyglass.sqlite'] + $config);
    DB::purge($name);

    Route::get('/record', function () {
        Spyglass::insert('spyglass_test_entries', ['name' => 'a']);

        return 'ok';
    });

    $this->get('/record')->assertOk()->assertContent('ok');
    $this->get('/record')->assertOk()->assertContent('ok');

    expect($this->spyglassErrors)->toHaveCount(1)
        ->and($this->spyglassErrors[0]->context['exception'])->not->toBeInstanceOf(QueryException::class);
    $this->spyglassErrors = [];

    // Testbench rolls back the migrations afterwards; an in-memory SQLite database lives only as long as its PDO.
    config()->set("database.connections.{$name}", $config);
    DB::purge($name);
    DB::connection($name)->setPdo($pdo);
});

it('gives its own connection a connect timeout, unless the application sets one', function (string $driver, array $options, array $expected) {
    $app = $this->bootApplication([
        'spyglass.storage.connection' => 'remote',
        'database.connections.remote' => ['driver' => $driver, 'host' => '127.0.0.1', 'options' => $options],
    ]);

    expect($app['config']->get('database.connections.spyglass.options'))->toBe($expected)
        ->and($app['config']->get('database.connections.remote.options'))->toBe($options);
})->with([
    'mysql' => ['mysql', [], [PDO::ATTR_TIMEOUT => 2]],
    'mariadb' => ['mariadb', [], [PDO::ATTR_TIMEOUT => 2]],
    'pgsql' => ['pgsql', [], [PDO::ATTR_TIMEOUT => 2]],
    'the option of the application' => ['mysql', [PDO::ATTR_TIMEOUT => 10], [PDO::ATTR_TIMEOUT => 10]],
    'a driver that may not accept it' => ['sqlsrv', [], []],
]);

it('reads the driver of a connection configured by url', function (string $url, string $connection, ?array $options, bool $bare) {
    $app = $this->bootApplication([
        'spyglass.storage.connection' => 'remote',
        'database.connections.remote' => $bare ? $url : ['url' => $url],
    ]);

    expect($app->make(Keepsuit\Spyglass\Spyglass::class)->connectionName())->toBe($connection)
        ->and($app['config']->get('database.connections.spyglass'))->toBe($options === null ? null : ['url' => $url, 'options' => $options]);
})->with([
    'mysql' => ['mysql://root@127.0.0.1/app', 'spyglass', [PDO::ATTR_TIMEOUT => 2]],
    'an alias of pgsql' => ['postgres://root@127.0.0.1/app', 'spyglass', [PDO::ATTR_TIMEOUT => 2]],
    'sqlite' => ['sqlite:///:memory:', 'remote', null],
])->with(['in an array' => false, 'as a bare string' => true]);

it('boots with a malformed storage url', function () {
    $app = $this->bootApplication([
        'spyglass.storage.connection' => 'remote',
        'database.connections.remote' => ['url' => 'mysql://root@:port'],
    ]);

    expect($app->make(Keepsuit\Spyglass\Spyglass::class)->connectionName())->toBe('spyglass');
});

it('stores nothing for a few seconds after a failed connection', function (int $secondsToRetry) {
    $this->freezeSecond();
    $name = Spyglass::connection()->getName();
    $pdo = Spyglass::connection()->getPdo();
    $connects = 0;
    $store = function (string $entry) {
        Spyglass::insert('spyglass_test_entries', ['name' => $entry]);
        Spyglass::flush();
    };

    Spyglass::connection()->setPdo(function () use (&$connects) {
        $connects++;

        throw new PDOException('Connection refused');
    });

    $store('a');
    $store('b');

    expect($connects)->toBe(1)
        ->and($this->spyglassErrors)->toHaveCount(1);
    $this->spyglassErrors = [];

    DB::connection($name)->setPdo($pdo);
    $this->travel($secondsToRetry)->seconds();
    $store('c');
    // Back to the time of the failure: a connection that succeeded since has ended the pause.
    $this->travel(-$secondsToRetry)->seconds();
    $store('d');

    expect(DB::table('spyglass_test_entries')->pluck('name')->all())->toBe(['c', 'd']);
})->with(['once they pass' => 5, 'when the clock is set back' => -3600]);

it('publishes the migrations in order, and each one once', function () {
    $this->artisan('vendor:publish', ['--tag' => 'spyglass-migrations'])->assertSuccessful();
    $this->travel(1)->minutes();
    // As an upgrade that adds a migration does.
    $this->artisan('vendor:publish', ['--tag' => 'spyglass-migrations'])->assertSuccessful();

    $published = glob(database_path('migrations/*_spyglass_*.php'));

    try {
        expect(array_map(fn (string $file) => substr(basename($file), 18), $published))->toBe([
            'create_spyglass_tables.php',
            'create_spyglass_alert_mutes_table.php',
        ]);
    } finally {
        array_map(unlink(...), $published);
    }
});
