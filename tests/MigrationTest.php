<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const SPYGLASS_TABLES = [
    'spyglass_entries', 'spyglass_groups', 'spyglass_buckets', 'spyglass_queue_failed_jobs', 'spyglass_schedule_tasks', 'spyglass_schedule_runs',
    'spyglass_alerts', 'spyglass_trace_rules',
];

function spyglassMigration(string $name): Migration
{
    return require __DIR__."/../database/migrations/{$name}.php";
}

function spyglassV05Migration(string $name): Migration
{
    return require __DIR__."/Fixtures/migrations-0.5/{$name}.php";
}

/**
 * Columns and indexes of the Spyglass tables, in an order that does not depend on how they were built.
 *
 * @return array<string, mixed>
 */
function spyglassSchema(): array
{
    return array_combine(SPYGLASS_TABLES, array_map(fn (string $table) => [
        'columns' => collect(Schema::getColumns($table))->map(fn (array $column) => Arr::only($column, ['name', 'type', 'nullable', 'default']))->sortBy('name')->values()->all(),
        'indexes' => collect(Schema::getIndexes($table))->map(fn (array $index) => Arr::only($index, ['name', 'columns', 'unique', 'primary']))->sortBy('name')->values()->all(),
    ], SPYGLASS_TABLES));
}

/**
 * The schema and every row of the tables the migration changes.
 *
 * @return array<string, mixed>
 */
function spyglassState(): array
{
    return [
        'schema' => spyglassSchema(),
        ...array_combine(['spyglass_entries', 'spyglass_groups'], array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(), ['spyglass_entries', 'spyglass_groups'])),
    ];
}

/**
 * The tables as the 0.5 migrations leave them, or as 0.4's left them without `$upgraded`.
 */
function installSpyglassV05(bool $upgraded = true): void
{
    foreach ([...SPYGLASS_TABLES, 'spyglass_queue_aggregates'] as $table) {
        Schema::dropIfExists($table);
    }

    spyglassV05Migration('create_spyglass_tables')->up();
    spyglassV05Migration('create_spyglass_alerts_table')->up();
    spyglassV05Migration('create_spyglass_trace_rules_table')->up();

    if ($upgraded) {
        spyglassV05Migration('update_spyglass_tables_for_0_5')->up();
    }
}

function seedSpyglassV05(): void
{
    $entry = ['tag' => null, 'body' => null, 'source_type' => null, 'source_id' => null];

    DB::table('spyglass_entries')->insert([
        ['kind' => 'exception', 'signature' => str_repeat('a', 40), 'recorded_at' => '2026-01-01 10:00:00.000', 'message' => 'Boom', ...$entry, 'body' => '{"trace":[],"cause":null}'],
        ['kind' => 'log', 'signature' => str_repeat('b', 40), 'recorded_at' => '2026-01-01 10:00:00.000', 'message' => 'Disk full', ...$entry, 'tag' => 'error'],
        ['kind' => 'request-trace', 'signature' => sha1('GET /'), 'recorded_at' => '2026-01-01 10:00:00.000', 'message' => 'GET /', ...$entry, 'source_type' => 'request', 'source_id' => 'trace-1'],
        ['kind' => 'http-calls', 'signature' => str_repeat('c', 40), 'recorded_at' => '2026-01-01 10:00:00.000', 'message' => 'GET api.example.com/', ...$entry, 'tag' => '503'],
    ]);

    $group = ['source_type' => '', 'source_hash' => '', 'source' => null, 'tag' => null, 'message' => null, 'count' => 0, 'last_seen_at' => '2026-01-01 10:00:00.000'];

    DB::table('spyglass_groups')->insert([
        ['kind' => 'exception', 'signature' => str_repeat('a', 40), ...$group, 'tag' => RuntimeException::class, 'message' => 'Boom', 'count' => 1],
        ['kind' => 'exception', 'signature' => str_repeat('a', 40), ...$group, 'source_type' => 'job', 'source_hash' => sha1('A'), 'source' => 'A', 'count' => 1],
        ['kind' => 'log', 'signature' => str_repeat('b', 40), ...$group, 'source_type' => 'command', 'source_hash' => sha1('backup'), 'source' => 'backup', 'count' => 1],
        ['kind' => 'heartbeat', 'signature' => sha1('scheduler'), ...$group],
    ]);
}

/**
 * Throws after the `$failAt`-th statement that writes, as a migration failing there would.
 *
 * @return object{writes: int, failAt: ?int}
 */
function injectMigrationFailure(): object
{
    $state = (object) ['writes' => 0, 'failAt' => null];

    DB::listen(function (QueryExecuted $query) use ($state) {
        if (preg_match('/\A\s*(select|pragma)\b/i', $query->sql) !== 1 && ++$state->writes === $state->failAt) {
            throw new RuntimeException('Injected failure');
        }
    });

    return $state;
}

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

it('upgrades the 0.5 tables and their rows to the schema of a fresh install, and back', function () {
    // Migrated by the Migrator, as a fresh install is.
    $fresh = spyglassSchema();

    installSpyglassV05();
    $old = spyglassSchema();
    seedSpyglassV05();
    // More than one chunk of the kind update.
    DB::table('spyglass_entries')->insert(array_map(fn (int $i) => ['kind' => 'exception', 'signature' => str_repeat('a', 40), 'recorded_at' => '2026-01-02 10:00:00.000', 'message' => "Bulk {$i}"], range(1, 1001)));
    $update = spyglassMigration('update_spyglass_tables_for_0_6');

    $update->up();

    expect(spyglassSchema())->toBe($fresh)
        ->and(DB::table('spyglass_entries')->distinct()->orderBy('kind')->pluck('kind')->all())->toBe(['exceptions', 'http-calls', 'logs', 'request-traces'])
        ->and(DB::table('spyglass_entries')->where('kind', 'exceptions')->count())->toBe(1002)
        // PostgreSQL pads `char` columns.
        ->and(DB::table('spyglass_groups')->orderBy('id')->get(['kind', 'fingerprint'])->map(fn (object $row) => [$row->kind, rtrim($row->fingerprint)])->all())->toBe([
            ['exceptions', str_repeat('a', 40)],
            ['exceptions', str_repeat('a', 40)],
            ['logs', str_repeat('b', 40)],
            ['heartbeat', sha1('scheduler')],
        ])
        ->and(DB::table('spyglass_entries')->whereNotNull('ref')->exists())->toBeFalse();

    $update->down();

    expect(spyglassSchema())->toBe($old)
        ->and(DB::table('spyglass_entries')->distinct()->orderBy('kind')->pluck('kind')->all())->toBe(['exception', 'http-calls', 'log', 'request-trace']);

    $update->up();

    expect(spyglassSchema())->toBe($fresh);
});

it('replaces the groups recorded under a new kind while it runs with the renamed ones', function () {
    installSpyglassV05();
    seedSpyglassV05();
    // As a process already on 0.6 records once the column is renamed.
    DB::table('spyglass_groups')->insert(['kind' => 'exceptions', 'signature' => str_repeat('a', 40), 'source_type' => 'job', 'source_hash' => sha1('A'), 'source' => 'A', 'count' => 1, 'last_seen_at' => '2026-01-01 10:05:00.000']);

    spyglassMigration('update_spyglass_tables_for_0_6')->up();

    expect(DB::table('spyglass_groups')->where('kind', 'exceptions')->where('source_type', 'job')->get(['source', 'last_seen_at'])->map(fn (object $row) => [$row->source, substr($row->last_seen_at, 0, 19)])->all())
        ->toBe([['A', '2026-01-01 10:00:00']]);
});

it('leaves a fresh install as it is', function () {
    $fresh = spyglassSchema();

    spyglassMigration('update_spyglass_tables_for_0_6')->up();

    expect(spyglassSchema())->toBe($fresh);
});

it('refuses the tables of a release before 0.5', function () {
    installSpyglassV05(upgraded: false);

    expect(fn () => spyglassMigration('update_spyglass_tables_for_0_6')->up())->toThrow(RuntimeException::class, 'install Spyglass 0.5 and run its migrations first');
});

it('runs again after failing at any statement', function (string $direction) {
    $failure = injectMigrationFailure();
    $update = spyglassMigration('update_spyglass_tables_for_0_6');
    $prepare = function () use ($update, $direction) {
        installSpyglassV05();
        seedSpyglassV05();

        if ($direction === 'down') {
            $update->up();
        }
    };

    $prepare();
    $failure->writes = 0;
    $update->{$direction}();
    $expected = spyglassState();
    $statements = $failure->writes;

    for ($failAt = 1; $failAt <= $statements; $failAt++) {
        $prepare();
        [$failure->writes, $failure->failAt] = [0, $failAt];

        expect(fn () => $update->{$direction}())->toThrow(RuntimeException::class, 'Injected failure');

        $failure->failAt = null;
        $update->{$direction}();

        expect(spyglassState())->toEqual($expected, "Failed after statement {$failAt}");
    }
})->with(['up', 'down']);
