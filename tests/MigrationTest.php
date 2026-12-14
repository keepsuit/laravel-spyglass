<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Tests\Fixtures\WithQueueModule;

uses(WithQueueModule::class);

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

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

it('upgrades the 0.4 tables and their rows to the schema of a fresh install, and back', function () {
    $shared = ['spyglass_entries', 'spyglass_groups', 'spyglass_queue_failed_jobs'];
    $fresh = schemaOf([...$shared, 'spyglass_buckets']);

    foreach (['spyglass_entries', 'spyglass_groups', 'spyglass_buckets', 'spyglass_queue_failed_jobs', 'spyglass_schedule_tasks', 'spyglass_schedule_runs'] as $table) {
        Schema::drop($table);
    }

    spyglassMigration('create_spyglass_tables')->up();
    $old = schemaOf([...$shared, 'spyglass_queue_aggregates']);
    seedSpyglassV04();
    $aggregates = rowsOf('spyglass_queue_aggregates', ['bucket', 'connection', 'queue', 'job', 'scope', 'queued', 'processed', 'failed', 'released', 'timed_out', 'duration_sum', 'duration_max']);
    $update = spyglassMigration('update_spyglass_tables_for_0_5');

    $update->up();

    expect(schemaOf([...$shared, 'spyglass_buckets']))->toBe($fresh)
        ->and(Schema::hasTable('spyglass_queue_aggregates'))->toBeFalse()
        ->and(array_map(fn (array $row) => [$row['tag'], json_decode($row['body'], true) ?? $row['body']], rowsOf('spyglass_entries', ['tag', 'body'])))->toBe([
            [null, ['trace' => [['file' => 'app/Foo.php', 'line' => 12, 'function' => 'handle']], 'cause' => ['class' => PDOException::class, 'message' => 'Gone away']]],
            [null, ['trace' => [], 'cause' => null]],
            [null, 'not json'],
            ['error', ['disk' => 'local']],
        ])
        ->and(array_map(fn (array $row) => [$row['kind'], $row['tag'], json_decode((string) $row['data'], true)], rowsOf('spyglass_groups', ['kind', 'tag', 'data'])))->toBe([
            ['exception', RuntimeException::class, ['file' => 'app/Foo.php', 'line' => 12]],
            ['exception', null, null],
            ['heartbeat', null, null],
        ])
        ->and(DB::table('spyglass_buckets')->orderBy('kind')->orderBy('tag')->orderBy('scope')->get(['kind', 'bucket', 'scope', 'tag', 'subject', 'count', 'sum', 'max'])
            ->map(fn (object $row) => [...(array) $row, 'bucket' => substr($row->bucket, 0, 19), 'count' => (int) $row->count, 'sum' => (int) $row->sum, 'max' => (int) $row->max])->all())->toBe([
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

    $update->down();

    expect(schemaOf([...$shared, 'spyglass_queue_aggregates']))->toBe($old)
        ->and(array_map(fn (array $row) => [$row['level'], json_decode($row['body'], true) ?? $row['body'], $row['cause_class'], $row['cause_message']], rowsOf('spyglass_entries', ['level', 'body', 'cause_class', 'cause_message'])))->toBe([
            [null, [['file' => 'app/Foo.php', 'line' => 12, 'function' => 'handle']], PDOException::class, 'Gone away'],
            [null, [], null, null],
            [null, 'not json', null, null],
            ['error', ['disk' => 'local'], null, null],
        ])
        ->and(rowsOf('spyglass_groups', ['class', 'file', 'line']))->toEqual([
            ['class' => RuntimeException::class, 'file' => 'app/Foo.php', 'line' => 12],
            ['class' => null, 'file' => null, 'line' => null],
            ['class' => null, 'file' => null, 'line' => null],
        ])
        ->and(collect(rowsOf('spyglass_queue_aggregates', array_keys($aggregates[0])))->sortBy(['bucket', 'connection', 'scope'])->values()->all())->toEqual($aggregates)
        // PostgreSQL pads `char` columns.
        ->and(array_map(fn (array $row) => array_map(rtrim(...), $row), rowsOf('spyglass_queue_failed_jobs', ['exception_class', 'fingerprint'])))->toBe([
            ['exception_class' => '', 'fingerprint' => ''],
            ['exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40)],
        ]);

    $update->up();

    expect(schemaOf([...$shared, 'spyglass_buckets']))->toBe($fresh);
});
