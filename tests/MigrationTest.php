<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Support\Text;
use Keepsuit\Spyglass\Tests\Fixtures\WithQueueModule;

uses(WithQueueModule::class);

const SPYGLASS_SHARED_TABLES = ['spyglass_entries', 'spyglass_groups', 'spyglass_queue_failed_jobs'];

const SPYGLASS_TABLES = [
    'spyglass_entries', 'spyglass_groups', 'spyglass_buckets', 'spyglass_queue_failed_jobs', 'spyglass_schedule_tasks', 'spyglass_schedule_runs',
    'spyglass_alerts', 'spyglass_trace_rules',
];

function spyglassMigration(string $name): Migration
{
    return require __DIR__."/../database/migrations/{$name}.php";
}

/**
 * Columns and indexes of `$tables`, in an order that does not depend on how they were built.
 *
 * @param  list<string>  $tables
 * @return array<string, mixed>
 */
function schemaOf(array $tables): array
{
    return array_combine($tables, array_map(fn (string $table) => [
        'columns' => collect(Schema::getColumns($table))->map(fn (array $column) => Arr::only($column, ['name', 'type', 'nullable', 'default']))->sortBy('name')->values()->all(),
        'indexes' => collect(Schema::getIndexes($table))->map(fn (array $index) => Arr::only($index, ['name', 'columns', 'unique', 'primary']))->sortBy('name')->values()->all(),
    ], $tables));
}

/**
 * @return list<array<string, mixed>>
 */
function rowsOf(string $table, array $columns): array
{
    return DB::table($table)->orderBy('id')->get($columns)->map(fn (object $row) => (array) $row)->all();
}

/**
 * Bucket rows without their id, which a copy run again renumbers.
 *
 * @return list<array<string, mixed>>
 */
function bucketsOf(): array
{
    return DB::table('spyglass_buckets')->orderBy('kind')->orderBy('tag')->orderBy('scope')->orderBy('subject')->get(['kind', 'bucket', 'scope', 'tag', 'subject', 'count', 'sum', 'max'])
        ->map(fn (object $row) => [...(array) $row, 'bucket' => substr($row->bucket, 0, 19), 'count' => (int) $row->count, 'sum' => (int) $row->sum, 'max' => (int) $row->max])->all();
}

/**
 * The schema and every row of the tables the migration changes.
 *
 * @return array<string, mixed>
 */
function spyglassState(): array
{
    $tables = [...SPYGLASS_SHARED_TABLES, Schema::hasTable('spyglass_buckets') ? 'spyglass_buckets' : 'spyglass_queue_aggregates'];

    return [
        'schema' => schemaOf($tables),
        ...array_combine(SPYGLASS_SHARED_TABLES, array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(), SPYGLASS_SHARED_TABLES)),
        'counters' => Schema::hasTable('spyglass_buckets') ? bucketsOf() : DB::table('spyglass_queue_aggregates')->orderBy('bucket')->orderBy('connection')->orderBy('queue')->orderBy('job')->orderBy('scope')
            ->get()->map(fn (object $row) => Arr::except((array) $row, 'id'))->all(),
    ];
}

function installSpyglassV04(): void
{
    foreach (['spyglass_entries', 'spyglass_groups', 'spyglass_buckets', 'spyglass_queue_aggregates', 'spyglass_queue_failed_jobs', 'spyglass_schedule_tasks', 'spyglass_schedule_runs'] as $table) {
        Schema::dropIfExists($table);
    }

    spyglassMigration('create_spyglass_tables')->up();
}

function seedSpyglassV04(): void
{
    DB::table('spyglass_entries')->insert([
        ['kind' => 'exception', 'signature' => str_repeat('a', 40), 'level' => null, 'recorded_at' => '2026-01-01 10:00:00.000', 'message' => 'Boom',
            'body' => '[{"file":"app/Foo.php","line":12,"function":"handle"}]', 'cause_class' => PDOException::class, 'cause_message' => 'Gone away'],
        ['kind' => 'exception', 'signature' => str_repeat('a', 40), 'level' => null, 'recorded_at' => '2026-01-01 10:01:00.000', 'message' => 'Boom',
            'body' => '[]', 'cause_class' => null, 'cause_message' => null],
        ['kind' => 'exception', 'signature' => str_repeat('a', 40), 'level' => null, 'recorded_at' => '2026-01-01 10:02:00.000', 'message' => 'Boom',
            'body' => 'not json', 'cause_class' => null, 'cause_message' => null],
        ['kind' => 'log', 'signature' => str_repeat('b', 40), 'level' => 'error', 'recorded_at' => '2026-01-01 10:00:00.000', 'message' => 'Disk full',
            'body' => '{"disk":"local"}', 'cause_class' => null, 'cause_message' => null],
    ]);

    DB::table('spyglass_groups')->insert([
        ['kind' => 'exception', 'signature' => str_repeat('a', 40), 'source_type' => '', 'source_hash' => '', 'source' => null, 'class' => RuntimeException::class,
            'message' => 'Boom', 'file' => 'app/Foo.php', 'line' => 12, 'count' => 3, 'last_seen_at' => '2026-01-01 10:02:00.000'],
        ['kind' => 'exception', 'signature' => str_repeat('a', 40), 'source_type' => 'job', 'source_hash' => sha1('A'), 'source' => 'A', 'class' => null,
            'message' => null, 'file' => null, 'line' => null, 'count' => 3, 'last_seen_at' => '2026-01-01 10:02:00.000'],
        ['kind' => 'health', 'signature' => str_repeat('c', 40), 'source_type' => '', 'source_hash' => '', 'source' => '{"advisory_id":"PKSA-1"}', 'class' => 'acme/cms',
            'message' => 'XSS', 'file' => null, 'line' => null, 'count' => 0, 'last_seen_at' => '2026-01-01 10:00:00.000'],
        ['kind' => 'health', 'signature' => str_repeat('d', 40), 'source_type' => '', 'source_hash' => '', 'source' => 'not json', 'class' => 'acme/blog',
            'message' => 'SQLi', 'file' => null, 'line' => null, 'count' => 0, 'last_seen_at' => '2026-01-01 10:00:00.000'],
        ['kind' => 'heartbeat', 'signature' => sha1('scheduler'), 'source_type' => '', 'source_hash' => '', 'source' => null, 'class' => null,
            'message' => null, 'file' => null, 'line' => null, 'count' => 0, 'last_seen_at' => '2026-01-01 10:00:00.000'],
    ]);

    $counters = ['queued' => 0, 'processed' => 0, 'failed' => 0, 'released' => 0, 'timed_out' => 0, 'duration_sum' => 0, 'duration_max' => 0];

    DB::table('spyglass_queue_aggregates')->insert([
        ['bucket' => '2026-01-01 10:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'scope' => '',
            ...$counters, 'queued' => 3, 'processed' => 2, 'failed' => 1, 'duration_sum' => 30, 'duration_max' => 20],
        ['bucket' => '2026-01-01 10:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'scope' => 'tenant:acme',
            ...$counters, 'failed' => 1, 'released' => 2, 'duration_sum' => 7, 'duration_max' => 4],
        ['bucket' => '2026-01-01 10:05:00', 'connection' => 'redis', 'queue' => 'emails:high', 'job' => 'B', 'scope' => '', ...$counters, 'queued' => 1],
    ]);

    DB::table('spyglass_queue_failed_jobs')->insert([
        ['uuid' => 'job-1', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'attempts' => 1, 'exception_class' => '', 'fingerprint' => '', 'failed_at' => '2026-01-01 10:00:00'],
        ['uuid' => 'job-2', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'attempts' => 1, 'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'failed_at' => '2026-01-01 10:00:00'],
    ]);
}

function installSpyglassV05(): void
{
    installSpyglassV04();
    spyglassMigration('update_spyglass_tables_for_0_5')->up();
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

it('upgrades the 0.4 tables and their rows, and back', function () {
    // The 0.5 schema: a fresh install without the 0.6 migration.
    spyglassMigration('update_spyglass_tables_for_0_6')->down();
    $fresh = schemaOf([...SPYGLASS_SHARED_TABLES, 'spyglass_buckets']);

    installSpyglassV04();
    $old = schemaOf([...SPYGLASS_SHARED_TABLES, 'spyglass_queue_aggregates']);
    seedSpyglassV04();
    // More than one chunk of the rewrite.
    DB::table('spyglass_entries')->insert(array_map(fn (int $i) => ['kind' => 'exception', 'signature' => str_repeat('e', 40), 'level' => null,
        'recorded_at' => '2026-01-02 10:00:00.000', 'message' => "Bulk {$i}", 'body' => '[]', 'cause_class' => LogicException::class, 'cause_message' => "Bulk {$i}"], range(1, 600)));
    $aggregates = rowsOf('spyglass_queue_aggregates', ['bucket', 'connection', 'queue', 'job', 'scope', 'queued', 'processed', 'failed', 'released', 'timed_out', 'duration_sum', 'duration_max']);
    $update = spyglassMigration('update_spyglass_tables_for_0_5');

    $update->up();

    expect(Schema::hasTable('spyglass_queue_aggregates'))->toBeFalse()
        ->and(array_map(fn (array $row) => [$row['tag'], json_decode($row['body'], true) ?? $row['body']], array_slice(rowsOf('spyglass_entries', ['tag', 'body']), 0, 4)))->toBe([
            [null, ['trace' => [['file' => 'app/Foo.php', 'line' => 12, 'function' => 'handle']], 'cause' => ['class' => PDOException::class, 'message' => 'Gone away']]],
            [null, ['trace' => [], 'cause' => null]],
            [null, 'not json'],
            ['error', ['disk' => 'local']],
        ])
        ->and(DB::table('spyglass_entries')->where('message', 'like', 'Bulk %')->orderBy('id')->pluck('body')->map(fn (string $body) => json_decode($body, true)['cause']['message'] ?? null)->all())
        ->toBe(array_map(fn (int $i) => "Bulk {$i}", range(1, 600)))
        ->and(array_map(fn (array $row) => [$row['kind'], $row['tag'], $row['source'], json_decode((string) $row['data'], true)], rowsOf('spyglass_groups', ['kind', 'tag', 'source', 'data'])))->toBe([
            ['exception', RuntimeException::class, null, ['file' => 'app/Foo.php', 'line' => 12]],
            ['exception', null, 'A', null],
            ['health', 'acme/cms', null, ['advisory_id' => 'PKSA-1']],
            ['health', 'acme/blog', null, null],
            ['heartbeat', null, null, null],
        ])
        ->and(bucketsOf())->toBe([
            ['kind' => 'queue:failed', 'bucket' => '2026-01-01 10:00:00', 'scope' => '', 'tag' => 'database:default', 'subject' => 'A', 'count' => 1, 'sum' => 0, 'max' => 0],
            ['kind' => 'queue:failed', 'bucket' => '2026-01-01 10:00:00', 'scope' => 'tenant:acme', 'tag' => 'database:default', 'subject' => 'A', 'count' => 1, 'sum' => 7, 'max' => 4],
            ['kind' => 'queue:processed', 'bucket' => '2026-01-01 10:00:00', 'scope' => '', 'tag' => 'database:default', 'subject' => 'A', 'count' => 2, 'sum' => 30, 'max' => 20],
            ['kind' => 'queue:queued', 'bucket' => '2026-01-01 10:00:00', 'scope' => '', 'tag' => 'database:default', 'subject' => 'A', 'count' => 3, 'sum' => 0, 'max' => 0],
            ['kind' => 'queue:queued', 'bucket' => '2026-01-01 10:05:00', 'scope' => '', 'tag' => 'redis:emails:high', 'subject' => 'B', 'count' => 1, 'sum' => 0, 'max' => 0],
            ['kind' => 'queue:released', 'bucket' => '2026-01-01 10:00:00', 'scope' => 'tenant:acme', 'tag' => 'database:default', 'subject' => 'A', 'count' => 2, 'sum' => 0, 'max' => 0],
        ])
        ->and(app(QueueQueries::class)->totals(now()->parse('2026-01-01 00:00'), now()->parse('2026-01-02 00:00'), ['queue', 'job'])->all())->toBe([
            ['connection' => 'database', 'queue' => 'default', 'job' => 'A', 'queued' => 3, 'processed' => 2, 'failed' => 1, 'released' => 0, 'timed_out' => 0, 'duration_sum' => 30, 'duration_max' => 20],
            ['connection' => 'redis', 'queue' => 'emails:high', 'job' => 'B', 'queued' => 1, 'processed' => 0, 'failed' => 0, 'released' => 0, 'timed_out' => 0, 'duration_sum' => 0, 'duration_max' => 0],
        ])
        ->and(rowsOf('spyglass_queue_failed_jobs', ['exception_class', 'fingerprint']))->toBe([
            ['exception_class' => null, 'fingerprint' => null],
            ['exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40)],
        ]);

    // Valid in 0.5, longer than `level` allows.
    DB::table('spyglass_entries')->where('kind', 'log')->update(['tag' => str_repeat('t', 40)]);
    DB::table('spyglass_buckets')->insert(['kind' => 'custom', 'bucket' => '2026-01-01 10:00:00', 'tag' => 'x', 'count' => 1]);

    $update->down();

    expect(schemaOf([...SPYGLASS_SHARED_TABLES, 'spyglass_queue_aggregates']))->toBe($old)
        ->and(array_map(fn (array $row) => [$row['level'], json_decode($row['body'], true) ?? $row['body'], $row['cause_class'], $row['cause_message']], array_slice(rowsOf('spyglass_entries', ['level', 'body', 'cause_class', 'cause_message']), 0, 4)))->toBe([
            [null, [['file' => 'app/Foo.php', 'line' => 12, 'function' => 'handle']], PDOException::class, 'Gone away'],
            [null, [], null, null],
            [null, 'not json', null, null],
            [str_repeat('t', 16), ['disk' => 'local'], null, null],
        ])
        ->and(array_map(fn (array $row) => [...$row, 'source' => json_decode((string) $row['source'], true) ?? $row['source']], rowsOf('spyglass_groups', ['class', 'source', 'file', 'line'])))->toEqual([
            ['class' => RuntimeException::class, 'source' => null, 'file' => 'app/Foo.php', 'line' => 12],
            ['class' => null, 'source' => 'A', 'file' => null, 'line' => null],
            ['class' => 'acme/cms', 'source' => ['advisory_id' => 'PKSA-1'], 'file' => null, 'line' => null],
            // Not valid JSON: no `data` could hold it.
            ['class' => 'acme/blog', 'source' => null, 'file' => null, 'line' => null],
            ['class' => null, 'source' => null, 'file' => null, 'line' => null],
        ])
        ->and(collect(rowsOf('spyglass_queue_aggregates', array_keys($aggregates[0])))->sortBy(['bucket', 'connection', 'scope'])->values()->all())->toEqual($aggregates)
        // PostgreSQL pads `char` columns.
        ->and(array_map(fn (array $row) => array_map(rtrim(...), $row), rowsOf('spyglass_queue_failed_jobs', ['exception_class', 'fingerprint'])))->toBe([
            ['exception_class' => '', 'fingerprint' => ''],
            ['exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40)],
        ]);

    $update->up();

    expect(schemaOf([...SPYGLASS_SHARED_TABLES, 'spyglass_buckets']))->toBe($fresh);
});

it('gives a fresh install the 0.5 columns and indexes', function () {
    $columns = fn (string $table) => collect(Schema::getColumns($table))->keyBy('name');
    $indexes = fn (string $table) => collect(Schema::getIndexes($table))->map(fn (array $index) => [$index['columns'], $index['unique']])->all();
    // SQLite keeps no length.
    $length = fn (array $column) => preg_match('/\((\d+)\)/', $column['type'], $match) === 1 ? (int) $match[1] : null;

    expect($columns('spyglass_entries')->keys()->all())->toContain('tag')->not->toContain('level', 'cause_class', 'cause_message')
        ->and($indexes('spyglass_entries'))->toContain([['kind', 'tag', 'recorded_at'], false])
        ->and($columns('spyglass_groups')->keys()->all())->toContain('tag', 'data')->not->toContain('class', 'file', 'line')
        ->and($indexes('spyglass_groups'))->toContain([['kind', 'source_type', 'tag', 'last_seen_at'], false])
        ->and($columns('spyglass_buckets')->keys()->all())->toContain('kind', 'bucket', 'scope', 'tag', 'subject', 'count', 'sum', 'max')
        ->and($indexes('spyglass_buckets'))->toContain([['kind', 'bucket', 'scope', 'tag', 'subject'], true], [['tag'], false])
        ->and($columns('spyglass_queue_failed_jobs')->only(['exception_class', 'fingerprint'])->pluck('nullable')->all())->toBe([true, true])
        ->and(Schema::hasTable('spyglass_queue_aggregates'))->toBeFalse();

    if (DB::getDriverName() !== 'sqlite') {
        expect($length($columns('spyglass_entries')['tag']))->toBe(64)
            ->and($length($columns('spyglass_groups')['tag']))->toBe(255)
            ->and($length($columns('spyglass_buckets')['tag']))->toBe(191)
            ->and($length($columns('spyglass_buckets')['subject']))->toBe(255);
    }
});

it('sums the aggregates whose queues share a bucket key once clipped or joined', function () {
    installSpyglassV04();
    $counters = ['scope' => '', 'queued' => 0, 'processed' => 0, 'failed' => 0, 'released' => 0, 'timed_out' => 0, 'duration_sum' => 0, 'duration_max' => 0];
    $long = str_repeat('q', 185);

    DB::table('spyglass_queue_aggregates')->insert([
        ['bucket' => '2026-01-01 10:00:00', 'connection' => 'database', 'queue' => "{$long}a", 'job' => 'A', ...$counters, 'processed' => 1, 'duration_sum' => 10, 'duration_max' => 10],
        ['bucket' => '2026-01-01 10:00:00', 'connection' => 'database', 'queue' => "{$long}b", 'job' => 'A', ...$counters, 'processed' => 2, 'failed' => 1, 'duration_sum' => 5, 'duration_max' => 4],
        ['bucket' => '2026-01-01 10:00:00', 'connection' => 'a', 'queue' => 'b:c', 'job' => 'J', ...$counters, 'queued' => 1],
        ['bucket' => '2026-01-01 10:00:00', 'connection' => 'a:b', 'queue' => 'c', 'job' => 'J', ...$counters, 'queued' => 2, 'processed' => 1, 'duration_sum' => 3, 'duration_max' => 3],
    ]);

    spyglassMigration('update_spyglass_tables_for_0_5')->up();

    // The tag the 0.5 writer stores for either queue.
    $clipped = Text::clip("database:{$long}a", 191);

    expect(bucketsOf())->toBe([
        ['kind' => 'queue:failed', 'bucket' => '2026-01-01 10:00:00', 'scope' => '', 'tag' => $clipped, 'subject' => 'A', 'count' => 1, 'sum' => 0, 'max' => 0],
        ['kind' => 'queue:processed', 'bucket' => '2026-01-01 10:00:00', 'scope' => '', 'tag' => 'a:b:c', 'subject' => 'J', 'count' => 1, 'sum' => 3, 'max' => 3],
        ['kind' => 'queue:processed', 'bucket' => '2026-01-01 10:00:00', 'scope' => '', 'tag' => $clipped, 'subject' => 'A', 'count' => 3, 'sum' => 15, 'max' => 10],
        ['kind' => 'queue:queued', 'bucket' => '2026-01-01 10:00:00', 'scope' => '', 'tag' => 'a:b:c', 'subject' => 'J', 'count' => 3, 'sum' => 0, 'max' => 0],
    ]);
});

it('runs the 0.5 migration again after failing at any statement', function (string $direction) {
    $failure = injectMigrationFailure();
    $update = spyglassMigration('update_spyglass_tables_for_0_5');
    $prepare = function () use ($update, $direction) {
        installSpyglassV04();
        seedSpyglassV04();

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

it('upgrades a 0.1 install through every migration to the schema of a fresh install', function () {
    $fresh = schemaOf(SPYGLASS_TABLES);

    // As 0.1 left it: `create_spyglass_tables` alone, unchanged since.
    foreach ([...SPYGLASS_TABLES, 'spyglass_queue_aggregates'] as $table) {
        Schema::dropIfExists($table);
    }

    spyglassMigration('create_spyglass_tables')->up();
    seedSpyglassV04();

    foreach (['create_spyglass_alerts_table', 'create_spyglass_trace_rules_table', 'update_spyglass_tables_for_0_5', 'update_spyglass_tables_for_0_6'] as $name) {
        spyglassMigration($name)->up();
    }

    expect(schemaOf(SPYGLASS_TABLES))->toBe($fresh)
        ->and(DB::table('spyglass_entries')->distinct()->orderBy('kind')->pluck('kind')->all())->toBe(['exceptions', 'logs'])
        ->and(DB::table('spyglass_groups')->distinct()->orderBy('kind')->pluck('kind')->all())->toBe(['exceptions', 'health', 'heartbeat']);
});

it('upgrades the 0.5 tables and their rows to the schema of a fresh install, and back', function () {
    // Migrated by the Migrator, as a fresh install is.
    $fresh = schemaOf(SPYGLASS_TABLES);

    installSpyglassV05();
    $old = schemaOf(SPYGLASS_TABLES);
    seedSpyglassV05();
    // More than one chunk of the kind update.
    DB::table('spyglass_entries')->insert(array_map(fn (int $i) => ['kind' => 'exception', 'signature' => str_repeat('a', 40), 'recorded_at' => '2026-01-02 10:00:00.000', 'message' => "Bulk {$i}"], range(1, 1001)));
    $update = spyglassMigration('update_spyglass_tables_for_0_6');

    $update->up();

    expect(schemaOf(SPYGLASS_TABLES))->toBe($fresh)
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

    expect(schemaOf(SPYGLASS_TABLES))->toBe($old)
        ->and(DB::table('spyglass_entries')->distinct()->orderBy('kind')->pluck('kind')->all())->toBe(['exception', 'http-calls', 'log', 'request-trace']);

    $update->up();

    expect(schemaOf(SPYGLASS_TABLES))->toBe($fresh);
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

it('does nothing when the 0.6 migration runs again', function () {
    $fresh = schemaOf(SPYGLASS_TABLES);

    spyglassMigration('update_spyglass_tables_for_0_6')->up();

    expect(schemaOf(SPYGLASS_TABLES))->toBe($fresh);
});

it('refuses to run the 0.6 migration before the 0.5 one', function () {
    installSpyglassV04();

    expect(fn () => spyglassMigration('update_spyglass_tables_for_0_6')->up())->toThrow(RuntimeException::class, 'Run update_spyglass_tables_for_0_5 before update_spyglass_tables_for_0_6');
});

it('runs the 0.6 migration again after failing at any statement', function (string $direction) {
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
