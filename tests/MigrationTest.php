<?php

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;

const SPYGLASS_TABLES = [
    'spyglass_entries', 'spyglass_groups', 'spyglass_buckets', 'spyglass_queue_failed_jobs', 'spyglass_schedule_tasks', 'spyglass_schedule_runs',
    'spyglass_alerts', 'spyglass_trace_rules',
];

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

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

it('gives a 0.6 install the schema of a fresh install', function () {
    $fresh = spyglassSchema();

    foreach ([...SPYGLASS_TABLES, 'spyglass_queue_aggregates'] as $table) {
        Schema::dropIfExists($table);
    }

    // The migrations a 0.6 installation has published, which 1.0 merges.
    foreach (['create_spyglass_tables', 'create_spyglass_alerts_table', 'create_spyglass_trace_rules_table', 'update_spyglass_tables_for_0_5', 'update_spyglass_tables_for_0_6'] as $name) {
        (require __DIR__."/Fixtures/migrations-0.6/{$name}.php")->up();
    }

    expect(spyglassSchema())->toBe($fresh);
});

it('drops every table and creates them again', function () {
    $fresh = spyglassSchema();
    $migration = require __DIR__.'/../database/migrations/create_spyglass_tables.php';

    $migration->down();

    expect(array_filter(SPYGLASS_TABLES, fn (string $table) => Schema::hasTable($table)))->toBe([]);

    $migration->up();

    expect(spyglassSchema())->toBe($fresh);
});
