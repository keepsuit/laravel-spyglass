<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionsModule;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Logs\LogsModule;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\QueueJob;
use Keepsuit\Spyglass\Tests\Fixtures\WithQueueModule;

uses(WithQueueModule::class);

beforeEach(function () {
    Date::setTestNow('2026-03-02 12:00:30');

    foreach ([ExceptionsModule::class, LogsModule::class, ScheduleModule::class] as $module) {
        $this->enableModule($this->app, $module);
    }
});

/**
 * @return array{int, string}
 */
function agentCommand(string $command, array $parameters = []): array
{
    $exitCode = Artisan::call($command, $parameters);

    return [$exitCode, Artisan::output()];
}

function agentJson(string $command, array $parameters = []): array
{
    [$exitCode, $output] = agentCommand($command, [...$parameters, '--json' => true]);

    expect($exitCode)->toBe(0, $output);

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function agentOccurrence(string $fingerprint, string $at, array $values = []): void
{
    DB::table(Sources::ENTRIES)->insert([
        'kind' => 'exception',
        'signature' => $fingerprint,
        'recorded_at' => $at,
        'message' => 'Boom',
        'body' => '{"trace":[],"cause":null}',
        'source_type' => 'request',
        'source' => 'GET /orders',
        ...$values,
    ]);
}

function agentFailedJob(string $uuid, string $failedAt, array $values = []): void
{
    DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'job' => 'App\\Jobs\\Sync', 'attempts' => 3,
        'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'failed_at' => $failedAt,
        'context' => json_encode(['tenant' => 'acme']),
        ...$values,
    ]);
}

function agentLog(string $level, string $message, string $at, array $values = []): void
{
    DB::table(LogsModule::ENTRIES)->insert([
        'kind' => 'log', 'signature' => sha1($level.$message), 'tag' => $level, 'message' => $message, 'recorded_at' => $at.'.000', ...$values,
    ]);
}

function agentTask(string $label, ?string $status = null, array $run = []): void
{
    DB::table(ScheduleModule::TASKS)->insert([
        'key' => sha1($label), 'label' => $label, 'type' => 'command', 'command' => "php artisan {$label}",
        'schedules' => json_encode([['expression' => '0 * * * *', 'timezone' => 'UTC', 'repeat_seconds' => null]]),
        'first_seen_at' => '2026-01-01 00:00:00', 'last_seen_at' => Date::now('UTC')->format('Y-m-d H:i:s'),
    ]);

    if ($status !== null) {
        DB::table(ScheduleModule::RUNS)->insert([
            'id' => (string) Str::ulid(), 'task' => sha1($label), 'started_at' => '2026-03-02 12:00:00', 'finished_at' => '2026-03-02 12:00:01',
            'duration_ms' => 1000, 'status' => $status, 'exit_code' => $status === 'success' ? 0 : 1, 'host' => 'web-1', ...$run,
        ]);
    }
}

it('summarizes each enabled module in the status', function () {
    $this->enableModule($this->app, HealthModule::class);

    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-02 10:00:00']);
    seedExceptionGroup(str_repeat('b', 40), ['last_seen_at' => '2026-02-20 10:00:00']);
    seedExceptionGroup(str_repeat('c', 40), ['last_seen_at' => '2026-03-02 10:00:00', 'resolved_at' => '2026-03-02 11:00:00']);
    agentFailedJob('job-new', '2026-03-02 09:00:00');
    agentFailedJob('job-old', '2026-02-20 09:00:00');
    agentTask('reports:send', 'failed');
    agentTask('cache:prune', 'success');
    agentLog('error', 'Payment declined', '2026-03-02 11:00:00');
    agentLog('info', 'User logged in', '2026-03-02 11:00:00');
    config()->set('database.connections.broken', ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x']);
    config()->set(moduleKey('health').'.connections', ['broken']);

    $status = agentJson('spyglass:status');

    expect($status['since'])->toBe('2026-03-01T12:00:30Z')
        ->and(array_keys($status['modules']))->toBe(['queue', 'exceptions', 'logs', 'schedule', 'health'])
        ->and($status['modules']['exceptions'])->toMatchArray(['summary' => '1 unresolved exceptions', 'count' => 1, 'has_more' => false, 'next' => 'spyglass:exceptions --unresolved'])
        ->and($status['modules']['exceptions']['items'][0]['fingerprint'])->toBe(str_repeat('a', 40))
        ->and($status['modules']['queue'])->toMatchArray(['count' => 1])
        ->and($status['modules']['queue']['items'][0]['uuid'])->toBe('job-new')
        ->and($status['modules']['schedule'])->toMatchArray(['count' => 1])
        ->and($status['modules']['schedule']['items'][0]['label'])->toBe('reports:send')
        ->and($status['modules']['logs'])->toMatchArray(['count' => 1])
        ->and($status['modules']['logs']['items'][0]['message'])->toBe('Payment declined')
        ->and(collect($status['modules']['health']['items'])->pluck('key')->all())->toContain('database:broken')
        ->and(collect($status['modules']['health']['items'])->pluck('status')->unique()->diff(['warning', 'error'])->all())->toBe([]);
});

it('marks a count past the counted items in the status', function () {
    foreach (range(1, 101) as $i) {
        seedExceptionGroup(sha1((string) $i), ['last_seen_at' => '2026-03-02 10:00:00']);
    }

    expect(agentJson('spyglass:status')['modules']['exceptions'])->toMatchArray(['summary' => '100+ unresolved exceptions', 'count' => 100, 'has_more' => true])
        ->and(agentJson('spyglass:status')['modules']['exceptions']['items'])->toHaveCount(5);
});

it('leaves disabled modules out of the status', function () {
    config()->set(moduleKey('logs').'.enabled', false);
    config()->set(moduleKey('queue').'.enabled', false);

    expect(array_keys(agentJson('spyglass:status')['modules']))->toBe(['exceptions', 'schedule']);
});

it('lists exception groups seen since a time, with filters and a limit', function () {
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-02 10:00:00', 'message' => str_repeat('x', 1500)]);
    seedExceptionGroup(str_repeat('b', 40), ['last_seen_at' => '2026-03-02 09:00:00', 'resolved_at' => '2026-03-02 11:00:00']);
    seedExceptionGroup(str_repeat('c', 40), ['last_seen_at' => '2026-02-25 10:00:00']);
    agentOccurrence(str_repeat('b', 40), '2026-03-02 09:00:00', ['scope' => 'tenant:acme']);

    $fingerprints = fn (array $report) => array_map(fn (array $item) => $item['fingerprint'][0], $report['items']);

    $all = agentJson('spyglass:exceptions');

    expect($fingerprints($all))->toBe(['a', 'b'])
        ->and(array_keys($all['items'][0]))->toBe(['fingerprint', 'class', 'message', 'location', 'count', 'status', 'ongoing', 'interval', 'active_minutes', 'first_seen_at', 'last_seen_at', 'resolved_at'])
        ->and($all['items'][0])->toMatchArray(['location' => 'app/Foo.php:1', 'status' => 'unresolved', 'first_seen_at' => '2026-03-01T10:00:00Z', 'last_seen_at' => '2026-03-02T10:00:00Z', 'resolved_at' => null])
        ->and(mb_strlen($all['items'][0]['message']))->toBe(1001)
        ->and($all['items'][0]['message'])->toEndWith('…')
        ->and($fingerprints(agentJson('spyglass:exceptions', ['--unresolved' => true])))->toBe(['a'])
        ->and($fingerprints(agentJson('spyglass:exceptions', ['--since' => '7d'])))->toBe(['a', 'b', 'c'])
        ->and($fingerprints(agentJson('spyglass:exceptions', ['--since' => '2026-03-02 09:30'])))->toBe(['a'])
        ->and($fingerprints(agentJson('spyglass:exceptions', ['--scope' => 'tenant:acme'])))->toBe(['b']);

    $limited = agentJson('spyglass:exceptions', ['--limit' => 1]);

    expect($fingerprints($limited))->toBe(['a'])
        ->and($limited['has_more'])->toBeTrue();
});

it('shows an exception with the throw-site frames, application frames, folded vendor frames and the latest occurrences', function () {
    config()->set(moduleKey('exceptions').'.application_packages', ['acme/*']);
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['last_seen_at' => '2026-03-02 10:00:00']);

    foreach (range(1, 7) as $i) {
        agentOccurrence($fingerprint, "2026-03-02 10:0{$i}:00", ['message' => "Boom {$i}", 'context' => json_encode(['tenant' => 'acme'])]);
    }

    $frames = [
        ['file' => 'vendor/laravel/framework/src/Foundation/Application.php', 'line' => 10, 'function' => 'call'],
        ['file' => 'vendor/laravel/framework/src/Pipeline.php', 'line' => 20, 'function' => 'handle'],
        ['file' => 'app/Http/Controllers/OrderController.php', 'line' => 30, 'function' => 'store'],
        ['file' => null, 'line' => null, 'function' => 'array_map'],
        ['file' => '/usr/share/php/Foo.php', 'line' => 1, 'function' => 'foo'],
        ['file' => 'vendor/laravel/framework/src/Router.php', 'line' => 50, 'function' => 'dispatch'],
        ['file' => 'vendor/laravel/framework/src/Kernel.php', 'line' => 60, 'function' => 'send'],
        ['file' => 'vendor/acme/billing/src/Charge.php', 'line' => 40, 'function' => 'charge'],
        ['file' => 'artisan', 'line' => 13, 'function' => 'handle'],
    ];

    agentOccurrence($fingerprint, '2026-03-02 10:09:00', ['body' => json_encode(['trace' => $frames, 'cause' => null])]);

    $exception = agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint]);

    expect(array_keys($exception))->toBe(['fingerprint', 'class', 'message', 'location', 'count', 'status', 'ongoing', 'interval', 'active_minutes', 'first_seen_at', 'last_seen_at', 'resolved_at', 'scope', 'trace', 'sources', 'occurrences_sampling', 'occurrences'])
        ->and($exception['trace'])->toBe([
            ...array_slice($frames, 0, 5),
            ['vendor_frames' => 2],
            ['file' => 'vendor/acme/billing/src/Charge.php', 'line' => 40, 'function' => 'charge'],
            ['file' => 'artisan', 'line' => 13, 'function' => 'handle'],
        ])
        ->and(agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint, '--full' => true])['trace'])->toBe($frames)
        ->and(agentCommand('spyglass:exceptions', ['fingerprint' => $fingerprint])[1])->not->toContain('Kernel.php')
        ->and(agentCommand('spyglass:exceptions', ['fingerprint' => $fingerprint, '--full' => true])[1])->toContain('Kernel.php')
        ->and($exception['occurrences'])->toHaveCount(5)
        ->and(array_column($exception['occurrences'], 'occurred_at'))->each->toStartWith('2026-03-02T10:0')
        ->and(substr($exception['occurrences'][1]['occurred_at'], 0, 16))->toBe('2026-03-02T10:07')
        ->and($exception['occurrences'][1]['context'])->toBe(['tenant' => 'acme'])
        ->and(array_column($exception['occurrences'], 'message'))->toBe([null, 'Boom 7', 'Boom 6', 'Boom 5', 'Boom 4'])
        ->and(array_keys($exception['occurrences'][0]))->toBe(['occurred_at', 'message', 'cause_class', 'cause_message', 'source_type', 'source', 'user_id', 'scope', 'scope_label', 'context'])
        ->and(agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint, '--limit' => 2])['occurrences'])->toHaveCount(2);
});

it('tells whether an exception is ongoing, how often it occurs and its active minutes', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['count' => 3, 'first_seen_at' => '2026-03-02 11:56:00', 'last_seen_at' => '2026-03-02 12:00:00']);
    agentOccurrence($fingerprint, '2026-03-02 11:58:00', ['scope' => 'tenant:acme']);
    agentOccurrence($fingerprint, '2026-03-02 12:00:00');
    $expected = ['ongoing' => true, 'interval' => 120, 'active_minutes' => 2];

    expect(agentJson('spyglass:exceptions')['items'][0])->toMatchArray($expected)
        ->and(agentJson('spyglass:status')['modules']['exceptions']['items'][0])->toMatchArray($expected)
        ->and(agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint]))->toMatchArray($expected)
        ->and(agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint, '--scope' => 'tenant:acme']))->toMatchArray(['ongoing' => true, 'interval' => null, 'active_minutes' => 1])
        ->and(agentCommand('spyglass:exceptions')[1])->toContain(' · status: unresolved · ongoing: yes · interval: ~2m · active_minutes: 2/60 · ')
        ->and(agentCommand('spyglass:exceptions', ['fingerprint' => $fingerprint])[1])->toContain("- ongoing: yes\n- interval: ~2m\n- active_minutes: 2/60\n");

    Date::setTestNow('2026-03-02 13:00:30');

    expect(agentJson('spyglass:exceptions')['items'][0])->toMatchArray(['ongoing' => false, 'interval' => 120, 'active_minutes' => 0]);
});

it('says the occurrences of an exception are sampled', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['last_seen_at' => '2026-03-02 10:00:00'], ['tenant:acme']);

    expect(agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint])['occurrences_sampling'])->toBe('at most one a minute per scope; count is exact')
        ->and(agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint, '--scope' => 'tenant:acme'])['occurrences_sampling'])->toBe('at most one a minute per scope; count is a lower bound')
        ->and(agentCommand('spyglass:exceptions', ['fingerprint' => $fingerprint])[1])->toContain("- occurrences_sampling: at most one a minute per scope; count is exact\n");
});

it('reads ongoing, interval and active minutes from the occurrences of a scope', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['count' => 3, 'first_seen_at' => '2026-03-02 11:30:00', 'last_seen_at' => '2026-03-02 12:00:00']);
    agentOccurrence($fingerprint, '2026-03-02 11:30:00', ['scope' => 'tenant:a']);
    agentOccurrence($fingerprint, '2026-03-02 11:59:00', ['scope' => 'tenant:b']);
    agentOccurrence($fingerprint, '2026-03-02 12:00:00', ['scope' => 'tenant:b']);
    $pace = fn (array $item) => array_intersect_key($item, array_flip(['ongoing', 'interval', 'active_minutes']));

    expect($pace(agentJson('spyglass:exceptions')['items'][0]))->toEqual(['ongoing' => true, 'interval' => 900, 'active_minutes' => 3])
        ->and($pace(agentJson('spyglass:exceptions', ['--scope' => 'tenant:a'])['items'][0]))->toEqual(['ongoing' => false, 'interval' => null, 'active_minutes' => 1])
        ->and($pace(agentJson('spyglass:exceptions', ['--scope' => 'tenant:b'])['items'][0]))->toEqual(['ongoing' => true, 'interval' => 60, 'active_minutes' => 2]);
});

it('fails on an unknown exception, in both formats', function () {
    expect(agentCommand('spyglass:exceptions', ['fingerprint' => 'nope', '--json' => true]))->toBe([1, json_encode(['error' => 'No exception [nope].'], JSON_PRETTY_PRINT)."\n"])
        ->and(agentCommand('spyglass:exceptions', ['fingerprint' => 'nope']))->toBe([1, "Error: No exception [nope].\n"]);
});

it('keeps spyglass:exception as a hidden alias of spyglass:exceptions with a fingerprint', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['last_seen_at' => '2026-03-02 10:00:00']);

    expect(agentCommand('spyglass:exception', ['fingerprint' => $fingerprint]))->toBe(agentCommand('spyglass:exceptions', ['fingerprint' => $fingerprint]))
        ->and(agentCommand('spyglass:exception', ['fingerprint' => $fingerprint])[1])->toStartWith("# Exception\n")
        ->and(Artisan::all()['spyglass:exception']->isHidden())->toBeTrue()
        ->and(Artisan::all()['spyglass:exceptions']->isHidden())->toBeFalse();
});

it('lists failed jobs without their payload', function () {
    $failer = app('queue.failer');
    $failer->log('database', 'default', json_encode(['uuid' => 'job-1', 'data' => ['secret' => 'SENTINEL-PAYLOAD']]), new RuntimeException('SENTINEL-EXCEPTION'));
    agentFailedJob('job-1', '2026-03-02 09:00:00');
    agentFailedJob('job-2', '2026-03-02 08:00:00', ['scope' => 'tenant:acme']);
    agentFailedJob('job-3', '2026-02-20 08:00:00');

    $jobs = agentJson('spyglass:jobs', ['--failed' => true]);
    [, $markdown] = agentCommand('spyglass:jobs', ['--failed' => true]);

    expect(array_column($jobs['items'], 'uuid'))->toBe(['job-1', 'job-2'])
        ->and($jobs['total'])->toBe(2)
        ->and(array_keys($jobs['items'][0]))->toBe(['uuid', 'failed_at', 'job', 'connection', 'queue', 'attempts', 'exception_class', 'fingerprint', 'scope', 'scope_label'])
        ->and($jobs['items'][1]['scope_label'])->toBe('tenant:acme')
        ->and($jobs['items'][0]['failed_at'])->toBe('2026-03-02T09:00:00Z')
        ->and($jobs['actions'])->toBe(['php artisan spyglass:retry <uuid>', 'php artisan spyglass:forget <uuid>', 'php artisan spyglass:exceptions <fingerprint>'])
        ->and(array_column(agentJson('spyglass:jobs', ['--failed' => true, '--scope' => 'tenant:acme'])['items'], 'uuid'))->toBe(['job-2'])
        ->and(json_encode($jobs).$markdown)->not->toContain('SENTINEL')
        ->and($failer->find('job-1'))->not->toBeNull();
});

it('requires --failed or a uuid to read jobs', function () {
    expect(agentCommand('spyglass:jobs'))->toBe([1, "Error: Pass --failed to list the failed jobs, or a uuid to show one.\n"])
        ->and(agentCommand('spyglass:jobs', ['uuid' => 'nope']))->toBe([1, "Error: No failed job [nope].\n"]);
});

it('shows a failed job with its context, settings and exception, without the rest of its payload', function () {
    app('queue.failer')->log('database', 'default', json_encode(['uuid' => 'job-1', 'maxTries' => 3, 'timeout' => 60, 'backoff' => '10,30', 'retryUntil' => 1772445600, 'data' => ['secret' => 'SENTINEL-PAYLOAD']]), new RuntimeException('SENTINEL-EXCEPTION'));
    agentFailedJob('job-1', '2026-03-02 09:00:00');
    seedExceptionGroup(str_repeat('a', 40), ['message' => 'Sync failed']);

    $job = agentJson('spyglass:jobs', ['uuid' => 'job-1']);
    [, $markdown] = agentCommand('spyglass:jobs', ['uuid' => 'job-1']);

    expect($job)->toMatchArray(['uuid' => 'job-1', 'context' => ['tenant' => 'acme'], 'fingerprint' => str_repeat('a', 40)])
        ->and($job['settings'])->toBe(['maxTries' => 3, 'maxExceptions' => null, 'timeout' => 60, 'backoff' => '10,30', 'retryUntil' => '2026-03-02T10:00:00Z'])
        ->and($job['exception'])->toBe(['message' => 'Sync failed', 'location' => 'app/Foo.php:1', 'status' => 'unresolved', 'trace' => []])
        ->and($job['actions'])->toBe(['php artisan spyglass:retry job-1', 'php artisan spyglass:forget job-1', 'php artisan spyglass:exceptions '.str_repeat('a', 40)])
        ->and($markdown)->toStartWith('# Failed job')
        ->and(json_encode($job).$markdown)->not->toContain('SENTINEL');
});

it('shows the first frames from the throw site on a failed job', function () {
    app('queue.failer')->log('database', 'default', json_encode(['uuid' => 'job-1']), new RuntimeException('Sync failed'));
    agentFailedJob('job-1', '2026-03-02 09:00:00');
    seedExceptionGroup(str_repeat('a', 40));
    agentOccurrence(str_repeat('a', 40), '2026-03-02 09:00:00', ['body' => json_encode(['cause' => null, 'trace' => [
        ['file' => 'vendor/laravel/framework/src/Queue/Queue.php', 'line' => 5, 'function' => 'availableAt'],
        ['file' => 'app/Jobs/Sync.php', 'line' => 6, 'function' => 'handle'],
    ]])]);

    expect(agentJson('spyglass:jobs', ['uuid' => 'job-1'])['exception']['trace'])->toBe([
        ['file' => 'vendor/laravel/framework/src/Queue/Queue.php', 'line' => 5, 'function' => 'availableAt'],
        ['file' => 'app/Jobs/Sync.php', 'line' => 6, 'function' => 'handle'],
    ]);
});

it('leaves exception references out of jobs and runs while the exceptions module is disabled', function () {
    config()->set(moduleKey('exceptions').'.enabled', false);
    app('queue.failer')->log('database', 'default', json_encode(['uuid' => 'job-1']), new RuntimeException('Boom'));
    agentFailedJob('job-1', '2026-03-02 09:00:00');
    agentTask('reports:send', 'failed', ['exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('f', 40)]);

    $jobs = agentJson('spyglass:jobs', ['--failed' => true]);
    $job = agentJson('spyglass:jobs', ['uuid' => 'job-1']);
    $task = agentJson('spyglass:schedule', ['task' => sha1('reports:send')]);

    expect(json_encode([$jobs, $job, $task]))->not->toContain(str_repeat('a', 40))->not->toContain(str_repeat('f', 40))->not->toContain('spyglass:exception')
        ->and($task['last_failed_run']['exception_class'])->toBe(RuntimeException::class)
        ->and($task['last_failed_run'])->not->toHaveKey('exception');
});

it('retries and forgets failed jobs through the index, so they are no longer listed', function (string $command, string $message) {
    QueueJob::dispatch('throw');
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--sleep' => 0]);
    $uuid = app('queue.failer')->ids()[0];

    expect(array_column(agentJson('spyglass:jobs', ['--failed' => true])['items'], 'uuid'))->toBe([$uuid]);

    // Not `Artisan::output()`: it holds the output of the nested `queue:*` call.
    $this->artisan($command, ['uuid' => $uuid])->expectsOutputToContain($message)->assertSuccessful();

    expect(agentJson('spyglass:jobs', ['--failed' => true])['items'])->toBe([]);

    $this->artisan($command, ['uuid' => $uuid])->expectsOutputToContain('Already retried or removed.')->assertFailed();
})->with([
    ['spyglass:retry', 'Retried.'],
    ['spyglass:forget', 'Deleted.'],
]);

it('lists failing scheduled tasks with the end of their output', function () {
    agentTask('reports:send', 'failed', ['output' => 'start '.str_repeat('x', 1200).' SQLSTATE[HY000] at the end', 'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('f', 40)]);
    agentTask('cache:prune', 'success');
    agentTask('never:run');

    $all = agentJson('spyglass:schedule');
    $failed = agentJson('spyglass:schedule', ['--failed' => true]);

    expect(array_column($all['items'], 'label'))->toBe(['cache:prune', 'never:run', 'reports:send'])
        // Missed: due every hour, without a run.
        ->and(array_column($failed['items'], 'label'))->toBe(['never:run', 'reports:send'])
        ->and($failed['items'][0])->toMatchArray(['last_status' => null, 'missed' => true])
        ->and($failed['items'][1])->toMatchArray(['last_status' => 'failed', 'missed' => false, 'schedules' => ['0 * * * * (UTC)'], 'next_run' => '2026-03-02T13:00:00Z']);
});

it('shows a scheduled task with its last failed run', function () {
    agentTask('reports:send', 'failed', ['started_at' => '2026-03-02 11:00:00', 'scope' => 'tenant:acme', 'output' => 'start '.str_repeat('x', 1200).' SQLSTATE[HY000] at the end', 'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('f', 40)]);
    DB::table(ScheduleModule::RUNS)->insert(['id' => (string) Str::ulid(), 'task' => sha1('reports:send'), 'started_at' => '2026-03-02 12:00:00', 'status' => 'success', 'exit_code' => 0, 'host' => 'web-1']);
    seedExceptionGroup(str_repeat('f', 40), ['message' => 'Mailer down']);

    $task = agentJson('spyglass:schedule', ['task' => sha1('reports:send')]);
    $run = $task['last_failed_run'];

    expect($task)->toMatchArray(['label' => 'reports:send', 'last_status' => 'success'])
        ->and($run)->toMatchArray(['status' => 'failed', 'started_at' => '2026-03-02T11:00:00Z', 'exit_code' => 1, 'scope_label' => 'tenant:acme', 'exception_class' => RuntimeException::class])
        ->and($run['fingerprint'])->toBe(str_repeat('f', 40))
        ->and($run['exception'])->toMatchArray(['message' => 'Mailer down'])
        ->and($run['output_tail'])->toStartWith('…')->toEndWith('at the end')
        ->and(mb_strlen($run['output_tail']))->toBe(1001)
        ->and(agentCommand('spyglass:schedule', ['task' => 'nope']))->toBe([1, "Error: No scheduled task [nope].\n"]);
});

it('lists log entries at a level and above', function () {
    agentLog('critical', 'Disk full', '2026-03-02 11:30:00');
    agentLog('error', str_repeat('y', 1200), '2026-03-02 11:00:00', ['body' => json_encode(['order' => 42])]);
    agentLog('warning', 'Slow query', '2026-03-02 10:00:00', ['scope' => 'tenant:acme']);
    agentLog('info', 'User logged in', '2026-03-02 10:00:00');
    agentLog('error', 'Old', '2026-02-20 10:00:00');

    $logs = agentJson('spyglass:logs');

    expect(array_column($logs['items'], 'level'))->toBe(['critical', 'error', 'warning'])
        ->and($logs['level'])->toBe('warning')
        ->and($logs['items'][0]['logged_at'])->toBe('2026-03-02T11:30:00Z')
        ->and(mb_strlen($logs['items'][1]['message']))->toBe(1001)
        ->and($logs['items'][1]['log_context'])->toBe('{"order":42}')
        ->and($logs['items'][2]['scope_label'])->toBe('tenant:acme')
        ->and(array_column(agentJson('spyglass:logs', ['--level' => 'error'])['items'], 'level'))->toBe(['critical', 'error'])
        ->and(array_column(agentJson('spyglass:logs', ['--scope' => 'tenant:acme'])['items'], 'message'))->toBe(['Slow query'])
        ->and(agentJson('spyglass:logs', ['--limit' => 2]))->toMatchArray(['has_more' => true])
        ->and(agentCommand('spyglass:logs', ['--level' => 'loud'])[0])->toBe(1);
});

it('prints compact Markdown by default, stored text in inline code and on one line', function () {
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-02 10:00:00', 'message' => "Unexpected <error>tag</error> in `Århus`\n  on line two"]);

    [$exitCode, $output] = agentCommand('spyglass:exceptions');

    expect($exitCode)->toBe(0)
        ->and($output)->toStartWith("# Exceptions\n\n- since: 2026-03-01T12:00:30Z\n- scope: -\n- has_more: no\n\n## items\n\n- fingerprint: `".str_repeat('a', 40).'` · ')
        ->and($output)->toContain('message: ``Unexpected <error>tag</error> in `Århus` ⏎ on line two`` · ');
});

it('drops empty fields from Markdown rows only', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['last_seen_at' => '2026-03-02 10:00:00']);
    agentOccurrence($fingerprint, '2026-03-02 10:01:00');

    [, $output] = agentCommand('spyglass:exceptions', ['fingerprint' => $fingerprint]);

    expect($output)->toContain("- resolved_at: -\n")
        ->and($output)->toMatch('/^- occurred_at: 2026-03-02T10:01:00Z · /m')
        ->and($output)->not->toMatch('/^- occurred_at: .*(message|cause_class|user_id):/m');
});

it('folds the scope label into the scope in Markdown', function () {
    agentLog('error', 'Labelled', '2026-03-02 11:00:00', ['scope' => 'tenant:acme']);
    Spyglass::resolveScopeLabelsUsing(fn (array $scopes) => ['tenant:acme' => 'Acme store']);

    [, $output] = agentCommand('spyglass:logs');

    expect($output)->toContain('scope: `tenant:acme` (Acme store)')->not->toContain('scope_label');
});

it('shows ongoing, interval and active minutes of the unresolved exceptions in the Markdown status', function () {
    seedExceptionGroup(str_repeat('a', 40), ['count' => 3, 'first_seen_at' => '2026-03-02 11:56:00', 'last_seen_at' => '2026-03-02 12:00:00'], ['tenant:acme']);
    DB::table(Sources::ENTRIES)->update(['recorded_at' => '2026-03-02 12:00:00']);

    [, $output] = agentCommand('spyglass:status');

    expect($output)->toContain("### exceptions\n\n- summary: 1 unresolved exceptions\n")
        ->and($output)->toMatch('/^- fingerprint: `a{40}` · .* · status: unresolved · ongoing: yes · interval: ~2m · active_minutes: 1\/60 · /m');
});

it('nests sections in the Markdown status', function () {
    [, $output] = agentCommand('spyglass:status');

    expect($output)->toContain("## modules\n")
        ->and($output)->toContain("### exceptions\n\n- summary: 0 unresolved exceptions\n- count: 0\n- has_more: no\n- items: none\n- next: `spyglass:exceptions --unresolved`\n");
});

it('rejects an invalid --since or --limit', function (array $options, string $error) {
    expect(agentCommand('spyglass:exceptions', $options))->toBe([1, "Error: {$error}\n"]);
})->with([
    'since' => [['--since' => 'yesterday-ish'], 'Invalid --since [yesterday-ish]: use a duration such as 30m, 24h, 7d, or a date.'],
    'limit zero' => [['--limit' => '0'], 'Invalid --limit: use a number from 1 to 100.'],
    'limit too high' => [['--limit' => '101'], 'Invalid --limit: use a number from 1 to 100.'],
    'limit not a number' => [['--limit' => 'all'], 'Invalid --limit: use a number from 1 to 100.'],
]);

it('exits with a clear message for a disabled module', function (string $command, string $module, array $parameters) {
    config()->set(moduleKey($module).'.enabled', false);

    expect(agentCommand($command, $parameters))->toBe([1, "Error: The Spyglass {$module} module is disabled.\n"])
        ->and(agentCommand($command, [...$parameters, '--json' => true])[1])->toContain('"error": "The Spyglass '.$module.' module is disabled."');
})->with([
    ['spyglass:exceptions', 'exceptions', []],
    ['spyglass:exceptions', 'exceptions', ['fingerprint' => 'x']],
    ['spyglass:jobs', 'queue', ['--failed' => true]],
    ['spyglass:jobs', 'queue', ['uuid' => 'x']],
    ['spyglass:schedule', 'schedule', []],
    ['spyglass:logs', 'logs', []],
    ['spyglass:http-calls', 'http-calls', []],
    ['spyglass:http-calls', 'http-calls', ['id' => '1']],
    ['spyglass:notifications', 'notifications', []],
    ['spyglass:health', 'health', []],
]);

it('reports the health checks and exits 0 even with a check in error', function () {
    $this->enableModule($this->app, HealthModule::class);
    config()->set(moduleKey('health').'.connections', ['broken']);

    $report = agentJson('spyglass:health');

    expect(collect($report['checks'])->firstWhere('key', 'database:broken')['status'])->toBe('error')
        ->and($report)->not->toHaveKey('advisories')
        ->and(agentCommand('spyglass:health')[1])->toContain('# Health');
});

it('reads the occurrences of a scope in the exception detail', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['last_seen_at' => '2026-03-02 10:00:00', 'count' => 9], ['tenant:acme', 'tenant:other', 'tenant:other']);

    $exception = agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint, '--scope' => 'tenant:other']);

    expect($exception)->toMatchArray(['scope' => 'tenant:other', 'count' => 2])
        ->and(array_unique(array_column($exception['occurrences'], 'scope')))->toBe(['tenant:other']);
});

it('resolves and reopens an exception in every scope', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['last_seen_at' => '2026-03-02 10:00:00'], ['tenant:acme']);

    expect(agentCommand('spyglass:resolve', ['fingerprint' => $fingerprint])[0])->toBe(0)
        ->and(agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint])['status'])->toBe('resolved')
        ->and(agentJson('spyglass:exceptions', ['--scope' => 'tenant:acme', '--unresolved' => true])['items'])->toBe([])
        // Idempotent.
        ->and(agentCommand('spyglass:resolve', ['fingerprint' => $fingerprint])[0])->toBe(0)
        ->and(agentCommand('spyglass:resolve', ['fingerprint' => $fingerprint, '--reopen' => true])[0])->toBe(0)
        ->and(agentJson('spyglass:exceptions', ['fingerprint' => $fingerprint])['status'])->toBe('unresolved');
});

it('fails to resolve an unknown exception or with the module disabled', function () {
    expect(agentCommand('spyglass:resolve', ['fingerprint' => 'nope']))->sequence(1, fn ($output) => $output->toContain('No exception [nope].'));

    config()->set(moduleKey('exceptions').'.enabled', false);

    expect(agentCommand('spyglass:resolve', ['fingerprint' => 'nope']))->sequence(1, fn ($output) => $output->toContain('module is disabled'));
});

it('fails to retry or forget with the queue module disabled', function (string $command) {
    config()->set(moduleKey('queue').'.enabled', false);

    expect(agentCommand($command, ['uuid' => 'nope']))->sequence(1, fn ($output) => $output->toContain('The Spyglass queue module is disabled.'));
})->with(['spyglass:retry', 'spyglass:forget']);
