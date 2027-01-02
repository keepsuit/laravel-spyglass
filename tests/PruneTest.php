<?php

use Illuminate\Support\Facades\DB;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Tests\Fixtures\FailingPruneModule;
use Keepsuit\Spyglass\Tests\Fixtures\TestModule;

beforeEach(function () {
    DB::table('spyglass_test_entries')->insert([
        ['name' => 'old', 'created_at' => now()->subDays(8)],
        ['name' => 'new', 'created_at' => now()->subDays(6)],
    ]);
});

it('prunes entries older than the module retention', function () {
    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(DB::table('spyglass_test_entries')->pluck('name')->all())->toBe(['new']);
});

it('prunes in batches of 1000 rows', function () {
    foreach (array_chunk(array_fill(0, 1000, ['name' => 'old', 'created_at' => now()->subDays(8)]), 300) as $rows) {
        DB::table('spyglass_test_entries')->insert($rows);
    }

    Spyglass::connection()->enableQueryLog();

    $this->artisan('spyglass:prune')->expectsOutputToContain('1001 deleted')->assertSuccessful();

    expect(Spyglass::connection()->getQueryLog())->toHaveCount(2)
        ->and(DB::table('spyglass_test_entries')->pluck('name')->all())->toBe(['new']);
});

it('does not prune disabled modules', function () {
    config()->set(moduleKey('test').'.enabled', false);

    $this->artisan('spyglass:prune')->assertSuccessful();

    expect(DB::table('spyglass_test_entries')->count())->toBe(2);
});

it('prunes the other modules when one fails, and reports the failure', function () {
    config()->set('spyglass.modules', [
        FailingPruneModule::class => ['enabled' => true],
        TestModule::class => ['enabled' => true, 'retention' => ['entries' => 7]],
    ]);

    $this->artisan('spyglass:prune')->expectsOutputToContain('failing')->assertFailed();

    expect(DB::table('spyglass_test_entries')->pluck('name')->all())->toBe(['new'])
        ->and($this->spyglassErrors)->toHaveCount(1)
        ->and($this->spyglassErrors[0]->message)->toContain('Prune failed');
    $this->spyglassErrors = [];
});

it('schedules the prune command daily, in the background and without a cache lock', function () {
    expect(pruneEvents())->toHaveCount(1)
        ->and(pruneEvents()[0]->expression)->toBe('0 0 * * *')
        ->and(pruneEvents()[0]->onOneServer)->toBeFalse()
        ->and(pruneEvents()[0]->runInBackground)->toBeTrue();
});

it('can disable the prune schedule', function () {
    expect(pruneEvents($this->bootApplication(['spyglass.schedule_prune' => false])))->toBeEmpty();
});

it('compares retention in UTC, whatever the application timezone', function () {
    $timezone = date_default_timezone_get();
    date_default_timezone_set('Pacific/Kiritimati');

    try {
        DB::table('spyglass_test_entries')->insert(['name' => 'recent', 'created_at' => now('UTC')->subDays(6)->subHours(20)->format('Y-m-d H:i:s')]);

        $this->artisan('spyglass:prune')->assertSuccessful();
    } finally {
        date_default_timezone_set($timezone);
    }

    expect(DB::table('spyglass_test_entries')->pluck('name')->sort()->values()->all())->toBe(['new', 'recent']);
});
