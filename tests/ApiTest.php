<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Http\Controllers\ExceptionsController;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Logs\LogsModule;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\CheckedModule;
use Keepsuit\Spyglass\Tests\Fixtures\QueueJob;
use Keepsuit\Spyglass\Tests\Fixtures\WithAllModules;

uses(WithAllModules::class);

beforeEach(function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
    // Read at request time, so modules added after boot are listed without registering their listeners.
    $this->enableModule($this->app, QueueModule::class);
    $this->enableModule($this->app, HealthModule::class);

    config([
        'queue.failed.driver' => 'database-uuids',
        'queue.failed.database' => config('database.default'),
    ]);
});

/**
 * @return list<Route>
 */
function apiRoutes(): array
{
    return array_values(array_filter(
        app('router')->getRoutes()->getRoutes(),
        fn (Route $route) => str_starts_with((string) $route->getName(), 'spyglass.api.'),
    ));
}

/**
 * @param  array<string, string>  $parameters
 * @return array{string, string}
 */
function apiRequest(Route $route, array $parameters = []): array
{
    $uri = preg_replace_callback('/\{(\w+)\}/', fn (array $match) => $parameters[$match[1]] ?? '1', $route->uri());

    return [in_array('POST', $route->methods(), true) ? 'postJson' : 'getJson', '/'.$uri];
}

function apiWidget(array $page, string $key): array
{
    return apiWidgets($page)->firstWhere('key', $key) ?? throw new RuntimeException("No widget [{$key}].");
}

/**
 * Every widget of a page, those of groups included.
 *
 * @return Collection<int, array<string, mixed>>
 */
function apiWidgets(array $page): Collection
{
    return collect($page['widgets'])->flatMap(fn (array $widget) => [$widget, ...($widget['widgets'] ?? [])]);
}

function apiItems(array $page, string $key): array
{
    return collect(apiWidget($page, $key)['items'])->pluck('value', 'key')->all();
}

function apiFailJob(): string
{
    QueueJob::dispatch('throw');
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--sleep' => 0]);

    return app('queue.failer')->ids()[0];
}

function apiTask(string $label, string $expression = '* * * * *'): void
{
    DB::table(ScheduleModule::TASKS)->insert([
        'key' => sha1($label), 'label' => $label, 'type' => 'closure', 'schedules' => json_encode([['expression' => $expression, 'timezone' => 'UTC', 'repeat_seconds' => null]]),
        'first_seen_at' => '2025-01-01 00:00:00', 'last_seen_at' => '2026-01-01 12:00:00',
    ]);
}

function apiLogEntry(string $level, string $message, string $body = '{}', string $at = '2026-03-01 12:00:00'): int
{
    return DB::table(Sources::ENTRIES)->insertGetId([
        'kind' => 'log', 'signature' => LogsModule::signature($level, $message), 'level' => $level, 'recorded_at' => $at,
        'message' => $message, 'body' => $body, 'source_type' => 'command', 'source' => 'backup', 'context' => '{"tenant":"a"}',
    ]);
}

it('denies every endpoint without authorization', function () {
    Spyglass::auth(fn () => false);

    expect(apiRoutes())->not->toBeEmpty();

    foreach (apiRoutes() as $route) {
        [$method, $uri] = apiRequest($route);

        $this->{$method}($uri)->assertForbidden();
    }
});

it('answers 404 on every endpoint of a disabled module, leaving its data untouched', function (string $module) {
    apiTask('inspire');
    $uuid = apiFailJob();
    seedExceptionGroup(str_repeat('a', 40));
    $parameters = ['task' => sha1('inspire'), 'uuid' => $uuid, 'fingerprint' => str_repeat('a', 40), 'id' => (string) apiLogEntry('error', 'Disk full')];

    config([moduleKey($module).'.enabled' => false]);

    $routes = array_filter(apiRoutes(), fn (Route $route) => explode('.', (string) $route->getName())[2] === $module);

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        [$method, $uri] = apiRequest($route, $parameters);

        $this->{$method}($uri)->assertNotFound();
    }

    expect(app('queue.failer')->find($uuid))->not->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table(Sources::GROUPS)->value('resolved_at'))->toBeNull()
        ->and($this->getJson('/spyglass/api')->json('modules.*.key'))->not->toContain($module)->toContain('test');
})->with(['schedule', 'queue', 'exceptions', 'logs', 'health']);

it('checks the CSRF token of an action', function () {
    // CSRF is not verified while running unit tests.
    $this->app['env'] = 'local';
    seedExceptionGroup(str_repeat('a', 40));

    $this->post('/spyglass/api/exceptions/'.str_repeat('a', 40).'/resolve')->assertStatus(419);
    $this->get('/spyglass/api/exceptions/'.str_repeat('a', 40).'/resolve')->assertMethodNotAllowed();
});

it('answers validation errors with JSON, whatever the request accepts', function () {
    $this->get('/spyglass/api/logs?level=loud')->assertUnprocessable()->assertJsonValidationErrors('level');
    $this->get('/spyglass/api/logs?page=99999999999')->assertUnprocessable()->assertJsonValidationErrors('page');
    $this->get('/spyglass/api/logs?page=0')->assertUnprocessable();
});

it('lists the enabled modules after the overview', function () {
    $modules = $this->getJson('/spyglass/api')->assertOk()->json('modules');

    expect($modules[0])->toBe(['key' => 'overview', 'label' => 'Overview'])
        ->and($modules)->toContain(['key' => 'queue', 'label' => 'Queue']);
});

it('describes the overview of the enabled modules', function () {
    Date::setTestNow('2026-03-01 12:30:00');
    apiTask('inspire');
    DB::table(ScheduleModule::RUNS)->insert([
        'id' => (string) Str::ulid(), 'task' => sha1('inspire'), 'started_at' => '2026-03-01 12:00:00', 'status' => 'failed', 'host' => 'web-1',
    ]);
    apiTask('archive', '0 0 1 1 *');
    DB::table(ScheduleModule::RUNS)->insert([
        'id' => (string) Str::ulid(), 'task' => sha1('archive'), 'started_at' => '2026-01-01 00:00:00', 'status' => 'success', 'host' => 'web-1',
    ]);
    apiTask('zeta', '20 12 * * *');
    DB::table(ScheduleModule::RUNS)->insert([
        'id' => (string) Str::ulid(), 'task' => sha1('zeta'), 'started_at' => '2026-03-01 12:20:00', 'status' => 'success', 'host' => 'web-1',
    ]);
    // The queue module joins after boot, without its listeners: the index row is written here.
    DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => $uuid = 'u-1', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'attempts' => 1,
        'exception_class' => 'E', 'fingerprint' => str_repeat('a', 40), 'failed_at' => '2026-03-01 12:00:00',
    ]);
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 12:00:00']);
    seedExceptionGroup(str_repeat('b', 40), ['resolved_at' => '2026-03-02 00:00:00']);
    apiLogEntry('error', 'Disk full', at: '2026-03-01 12:00:00');
    apiLogEntry('error', 'Old', at: '2026-02-20 12:00:00');

    $page = $this->getJson('/spyglass/api/overview')->assertOk()->json();
    $metrics = collect($page['widgets'])->where('type', 'metric')->keyBy('key');

    expect($page['title'])->toBe('Overview')
        ->and($metrics['unresolved_exceptions'])->toMatchArray(['value' => 1, 'tone' => 'error', 'link' => 'exceptions?status=unresolved'])
        ->and($metrics['failed_jobs_total'])->toMatchArray(['value' => 1, 'tone' => 'error', 'link' => 'queue'])
        ->and($metrics['tasks_attention'])->toMatchArray(['value' => 1, 'tone' => 'warning'])
        ->and($metrics['log_entries']['value'])->toBe(1)
        ->and($metrics->keys()->all())->toBe(['log_entries', 'unresolved_exceptions', 'tasks_attention', 'failed_jobs_total', 'processed_jobs'])
        ->and(collect($page['widgets'])->where('type', 'group')->pluck('key')->all())->toBe(['logs', 'exceptions', 'schedule', 'queue'])
        ->and(apiWidget($page, 'queue'))->toMatchArray(['more' => 'queue'])->not->toHaveKey('width')
        ->and(apiWidget($page, 'logs'))->toMatchArray(['width' => 'half'])
        ->and(array_column(apiWidget($page, 'queue')['widgets'], 'key'))->toBe(['throughput', 'failed_jobs'])
        ->and(apiWidget($page, 'unresolved')['rows'][0]['fingerprint'])->toBe(str_repeat('a', 40))
        ->and(apiWidget($page, 'failed_jobs'))->toMatchArray(['link' => 'queue/failed-jobs/{uuid}'])
        ->and(apiWidget($page, 'failed_jobs')['rows'][0]['uuid'])->toBe($uuid)
        ->and(apiWidget($page, 'tasks')['rows'][0])->toMatchArray(['name' => ['text' => 'inspire', 'note' => null, 'title' => null], 'last_status' => 'failed'])
        ->and(array_column(apiWidget($page, 'latest_logs')['rows'], 'message'))->toBe(['Disk full'])
        ->and(apiWidget($page, 'logs')['widgets'][0])->toMatchArray(['key' => 'recorded', 'style' => 'bars'])
        // Those needing attention first, then by their latest run.
        ->and(array_column(array_column(apiWidget($page, 'tasks')['rows'], 'name'), 'text'))->toBe(['inspire', 'zeta', 'archive'])
        ->and(apiWidget($page, 'throughput')['type'])->toBe('series');

    // Every link and "more" leads to a page of the API.
    foreach (apiWidgets($page)->flatMap(fn (array $widget) => array_filter([$widget['link'] ?? null, $widget['more'] ?? null])) as $link) {
        $path = preg_replace('/\{(\w+)\}/', '1', $link);
        expect(collect(apiRoutes())->contains(fn (Route $route) => $route->matches(Request::create('/spyglass/api/'.strtok($path, '?')), false)))->toBeTrue();
    }
});

it('leaves disabled modules out of the overview, without querying them', function () {
    config([moduleKey('queue').'.enabled' => false, moduleKey('exceptions').'.enabled' => false]);
    Spyglass::connection()->enableQueryLog();

    $page = $this->getJson('/spyglass/api/overview')->assertOk()->json();

    expect(apiWidgets($page)->pluck('key')->all())->not->toContain('queue', 'failed_jobs', 'throughput', 'exceptions', 'unresolved', 'unresolved_exceptions')->toContain('schedule', 'tasks', 'logs')
        ->and(collect(Spyglass::connection()->getQueryLog())->pluck('query')->implode(' '))->not->toContain('spyglass_queue', 'spyglass_groups');
});

it('shows an empty overview when every module is disabled', function () {
    foreach (['schedule', 'queue', 'exceptions', 'logs', 'health'] as $module) {
        config([moduleKey($module).'.enabled' => false]);
    }

    expect($this->getJson('/spyglass/api/overview')->assertOk()->json('widgets'))->toBe([]);
});

it('describes the schedule', function () {
    Date::setTestNow('2026-01-01 12:00:30');
    apiTask('inspire');
    DB::table(ScheduleModule::RUNS)->insert([
        'id' => (string) Str::ulid(), 'task' => sha1('inspire'), 'started_at' => '2026-01-01 12:00:00.250',
        'finished_at' => '2026-01-01 12:00:01.250', 'duration_ms' => 1000, 'status' => 'failed', 'exit_code' => 1, 'host' => 'web-1',
        'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'output' => 'secret',
    ]);

    $tasks = apiWidget($this->getJson('/spyglass/api/schedule')->assertOk()->json(), 'tasks');

    expect($tasks)->toMatchArray(['type' => 'table', 'link' => 'schedule/{key}', 'pagination' => null])
        ->and(collect($tasks['columns'])->firstWhere('key', 'last_status')['tones'])->toMatchArray(['success' => 'ok', 'failed' => 'error'])
        ->and($tasks['rows'][0])->toMatchArray([
            'key' => sha1('inspire'),
            'last_status' => 'failed',
            'last_started_at' => '2026-01-01T12:00:00.250Z',
            'last_duration_ms' => 1000,
            'next_run' => '2026-01-01T12:01:00.000Z',
            'missed' => false,
        ])
        ->and($tasks['rows'][0]['recent'][array_key_last($tasks['rows'][0]['recent'])])->toBe(['status' => 'failed', 'started_at' => '2026-01-01T12:00:00.250Z'])
        // Only declared columns and the values links need.
        ->and($tasks['rows'][0])->not->toHaveKey('command');

    $page = $this->getJson('/spyglass/api/schedule/'.sha1('inspire'))->assertOk()->json();

    expect($page['title'])->toBe('inspire')
        ->and(apiItems($page, 'task')['schedule_lines'])->toBe(['* * * * * (UTC)'])
        ->and(apiItems($page, 'task')['environment_list'])->toBe('All')
        ->and(apiWidget($page, 'runs'))->toMatchArray(['pagination' => ['page' => 1, 'per_page' => 25, 'has_more' => false, 'total' => null]])
        ->and(apiWidget($page, 'runs')['rows'][0])->toMatchArray([
            'status' => 'failed',
            'host' => 'web-1',
            'duration_ms' => 1000,
            'exception' => ['label' => RuntimeException::class, 'url' => 'exceptions/'.str_repeat('a', 40)],
        ]);

    $this->getJson('/spyglass/api/schedule/missing')->assertNotFound();
});

it('describes the queue', function () {
    // Bucket-aligned: the last hour still holds the 11:00 bucket at 12:04.
    Date::setTestNow('2026-01-01 12:04:00');
    DB::table(QueueModule::AGGREGATES)->insert([
        ['bucket' => '2026-01-01 11:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'processed' => 4, 'failed' => 1, 'duration_max' => 30],
        ['bucket' => '2026-01-01 11:05:00', 'connection' => 'database', 'queue' => 'emails', 'job' => 'B', 'processed' => 2, 'failed' => 0, 'duration_max' => 10],
    ]);
    DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => 'u-1', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'attempts' => 1,
        'exception_class' => 'E', 'fingerprint' => str_repeat('a', 40), 'failed_at' => '2026-01-01 11:00:00', 'scope' => 'tenant:acme', 'context' => '{"tenant":"acme"}',
    ]);
    Spyglass::resolveScopeLabelsUsing(fn (array $scopes) => ['tenant:acme' => 'Acme']);

    $page = $this->getJson('/spyglass/api/queue?range=1h')->assertOk()->json();

    expect(apiWidgets($page)->pluck('label')->take(3)->all())->toBe(['Queued', 'Pending', 'Processed'])
        ->and(apiWidget($page, 'pending')['value'])->toBe(0)
        ->and(apiWidget($page, 'processed'))->toBe(['type' => 'metric', 'key' => 'processed', 'label' => 'Processed', 'value' => 6, 'filters' => ['range', 'queue', 'job']])
        // Every 5-minute bucket from 11:00 to 12:00, empty ones as zero.
        ->and(apiWidget($page, 'throughput'))->toMatchArray(['step' => 300])
        ->and(apiWidget($page, 'throughput')['points'])->toHaveCount(13)
        ->and(apiWidget($page, 'throughput')['points'][0])->toMatchArray(['bucket' => '2026-01-01T11:00:00.000Z', 'processed' => 4, 'failed' => 1])
        ->and(apiWidget($page, 'throughput')['points'][12])->toMatchArray(['bucket' => '2026-01-01T12:00:00.000Z', 'processed' => 0])
        ->and(apiWidget($page, 'jobs')['rows'][0])->toMatchArray(['job' => ['label' => 'A', 'url' => 'queue?range=1h&job=A'], 'connection' => 'database', 'queue' => 'default'])
        ->and(apiWidget($page, 'sizes')['rows'])->toHaveCount(2)
        ->and(apiWidget($page, 'failed_jobs'))->toMatchArray([
            'link' => 'queue/failed-jobs/{uuid}',
            'pagination' => ['page' => 1, 'per_page' => 25, 'has_more' => false, 'total' => 1],
            'filters' => ['queue', 'job', 'scope'],
        ])
        ->and(apiWidget($page, 'failed_jobs')['rows'][0])->toBe([
            'uuid' => 'u-1',
            'failed_at' => '2026-01-01T11:00:00.000Z',
            'job' => ['label' => 'A', 'url' => null],
            'connection' => 'database',
            'queue' => 'default',
            'exception' => ['label' => 'E', 'url' => 'exceptions/'.str_repeat('a', 40)],
            'attempts' => 1,
            'scope_label' => 'Acme',
        ])
        ->and(collect($page['filters'])->pluck('key')->all())->toBe(['range', 'queue', 'job', 'scope']);

    $filtered = $this->getJson('/spyglass/api/queue?queue=emails&range=7d')->assertOk()->json();

    expect(apiWidget($filtered, 'processed')['value'])->toBe(2)
        ->and(array_column(apiWidget($filtered, 'sizes')['rows'], 'queue'))->toBe(['emails'])
        ->and(apiWidget($filtered, 'failed_jobs')['rows'])->toBe([])
        ->and($filtered['filters'][0]['value'])->toBe('7d');

    // Aggregates without scopes ignore the scope filter instead of showing zeros.
    $scoped = $this->getJson('/spyglass/api/queue?scope=tenant:other')->assertOk()->json();

    expect(apiWidget($scoped, 'processed')['value'])->toBe(6)
        ->and(apiWidget($scoped, 'failed_jobs')['rows'])->toBe([]);

    config([moduleKey('queue').'.aggregate_by_scope' => true]);
    $scoped = $this->getJson('/spyglass/api/queue?scope=tenant:other')->assertOk()->json();

    expect(apiWidget($scoped, 'processed'))->toMatchArray(['value' => 0, 'filters' => ['range', 'queue', 'job', 'scope']]);

    $this->getJson('/spyglass/api/queue?range=1y')->assertUnprocessable();
    $this->getJson('/spyglass/api/queue?queue[]=x')->assertUnprocessable();
});

it('shows a failed job with its index row and exception group', function () {
    // Laravel applies `app.timezone` at boot.
    config(['app.timezone' => 'Europe/Rome']);
    date_default_timezone_set('Europe/Rome');
    $this->beforeApplicationDestroyed(fn () => date_default_timezone_set('UTC'));
    Date::setTestNow(Date::parse('2026-01-01 11:00:00', 'UTC'));
    $uuid = apiFailJob();
    DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'job' => QueueJob::class, 'attempts' => 1,
        'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'failed_at' => '2026-01-01 11:00:00',
    ]);

    $page = $this->getJson("/spyglass/api/queue/failed-jobs/{$uuid}")->assertOk()->json();
    $items = apiItems($page, 'job');

    expect($items)->toMatchArray([
        'uuid' => $uuid,
        'job' => QueueJob::class,
        'attempts' => 1,
        'failed_at' => '2026-01-01T11:00:00.000Z',
        'exception_group' => ['label' => RuntimeException::class, 'url' => 'exceptions/'.str_repeat('a', 40)],
    ])
        ->and($items['payload'])->toBeArray()->toHaveKey('uuid', $uuid)
        ->and(collect(apiWidget($page, 'job')['actions'])->pluck('url')->all())->toBe(["queue/failed-jobs/{$uuid}/retry", "queue/failed-jobs/{$uuid}/delete"]);

    config([moduleKey('exceptions').'.enabled' => false]);

    expect(apiItems($this->getJson("/spyglass/api/queue/failed-jobs/{$uuid}")->json(), 'job')['exception_group'])
        ->toBe(['label' => RuntimeException::class, 'url' => null]);

    $this->getJson('/spyglass/api/queue/failed-jobs/missing')->assertNotFound()->assertJson(['message' => 'Already retried or removed.']);
});

it('retries a failed job', function () {
    $uuid = apiFailJob();

    $this->postJson("/spyglass/api/queue/failed-jobs/{$uuid}/retry")->assertOk()->assertExactJson(['outcome' => 'done', 'message' => null]);

    expect(app('queue.failer')->find($uuid))->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(1);

    $this->postJson("/spyglass/api/queue/failed-jobs/{$uuid}/retry")->assertNotFound()->assertExactJson(['outcome' => 'missing', 'message' => 'Already retried or removed.']);
});

it('deletes a failed job', function () {
    $uuid = apiFailJob();

    $this->postJson("/spyglass/api/queue/failed-jobs/{$uuid}/delete")->assertOk()->assertExactJson(['outcome' => 'done', 'message' => null]);

    expect(app('queue.failer')->find($uuid))->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0);

    $this->postJson("/spyglass/api/queue/failed-jobs/{$uuid}/delete")->assertNotFound()->assertExactJson(['outcome' => 'missing', 'message' => 'Already retried or removed.']);
});

it('reports a failed retry or delete as a conflict', function (string $action, string $command) {
    $uuid = apiFailJob();
    Artisan::registerCommand(new ClosureCommand("queue:{$command} {id*}", fn () => 1));

    $this->postJson("/spyglass/api/queue/failed-jobs/{$uuid}/{$action}")->assertConflict()->assertExactJson(['outcome' => 'failed', 'message' => 'The command failed.']);

    expect(app('queue.failer')->find($uuid))->not->toBeNull();
})->with([['retry', 'retry'], ['delete', 'forget']]);

it('describes exceptions', function () {
    seedExceptionGroup(str_repeat('a', 40), ['line' => 12, 'count' => 3, 'last_seen_at' => '2026-03-01 12:00:00']);
    seedExceptionGroup(str_repeat('b', 40), ['class' => LogicException::class, 'resolved_at' => '2026-03-02 00:00:00']);

    $groups = apiWidget($this->getJson('/spyglass/api/exceptions')->assertOk()->json(), 'groups');

    expect($groups['link'])->toBe('exceptions/{fingerprint}')
        ->and(collect($groups['columns'])->firstWhere('key', 'status')['tones'])->toBe(['unresolved' => 'error', 'resolved' => 'ok'])
        ->and($groups['rows'][0])->toMatchArray(['location' => 'app/Foo.php:12', 'count' => 3, 'status' => 'unresolved', 'last_seen_at' => '2026-03-01T12:00:00.000Z'])
        ->and($groups['rows'][1])->toMatchArray(['fingerprint' => str_repeat('b', 40), 'status' => 'resolved']);

    $unresolved = apiWidget($this->getJson('/spyglass/api/exceptions?status=unresolved')->json(), 'groups');

    expect(array_column($unresolved['rows'], 'fingerprint'))->toBe([str_repeat('a', 40)]);

    $this->getJson('/spyglass/api/exceptions?status=open')->assertUnprocessable();
});

it('marks ongoing exception groups and shows their interval and active minutes', function () {
    Date::setTestNow('2026-03-01 12:01:30');
    seedExceptionGroup(str_repeat('a', 40), ['count' => 3, 'first_seen_at' => '2026-03-01 11:56:00', 'last_seen_at' => '2026-03-01 12:00:00'], ['tenant:a']);
    seedExceptionGroup(str_repeat('b', 40), ['last_seen_at' => '2026-03-01 09:00:00']);
    DB::table(Sources::ENTRIES)->where('signature', str_repeat('a', 40))->update(['recorded_at' => '2026-03-01 12:00:00']);

    $groups = apiWidget($this->getJson('/spyglass/api/exceptions')->assertOk()->json(), 'groups');

    expect(collect($groups['columns'])->firstWhere('key', 'ongoing'))->toBe(['key' => 'ongoing', 'label' => 'Ongoing', 'type' => 'status', 'tones' => ['ongoing' => 'error']])
        ->and(array_column($groups['rows'], 'ongoing', 'fingerprint'))->toBe([str_repeat('a', 40) => 'ongoing', str_repeat('b', 40) => null])
        ->and(apiItems($this->getJson('/spyglass/api/exceptions/'.str_repeat('a', 40))->assertOk()->json(), 'group'))
        ->toMatchArray(['ongoing' => true, 'interval' => '~2m', 'active_minutes' => '1/60'])
        ->and(apiItems($this->getJson('/spyglass/api/exceptions/'.str_repeat('b', 40))->assertOk()->json(), 'group'))
        ->toMatchArray(['ongoing' => false, 'interval' => null, 'active_minutes' => '0/60'])
        ->and(collect(apiWidget($this->getJson('/spyglass/api/exceptions/'.str_repeat('a', 40))->json(), 'group')['items'])->pluck('label', 'key')->only(['ongoing', 'active_minutes'])->all())
        ->toBe(['ongoing' => 'Ongoing', 'active_minutes' => 'Minutes with occurrences, last hour']);
});

it('marks ongoing exception groups by the occurrences of the scope', function () {
    Date::setTestNow('2026-03-01 12:00:30');
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['count' => 2, 'first_seen_at' => '2026-03-01 11:00:00', 'last_seen_at' => '2026-03-01 12:00:00'], ['tenant:a', 'tenant:b']);
    DB::table(Sources::ENTRIES)->where('scope', 'tenant:a')->update(['recorded_at' => '2026-03-01 11:00:00']);
    DB::table(Sources::ENTRIES)->where('scope', 'tenant:b')->update(['recorded_at' => '2026-03-01 12:00:00']);
    $ongoing = fn (string $scope) => apiWidget($this->getJson("/spyglass/api/exceptions?scope={$scope}")->assertOk()->json(), 'groups')['rows'][0]['ongoing'];
    $page = fn (string $scope) => apiItems($this->getJson("/spyglass/api/exceptions/{$fingerprint}?scope={$scope}")->assertOk()->json(), 'group');

    expect($ongoing('tenant:a'))->toBeNull()
        ->and($ongoing('tenant:b'))->toBe('ongoing')
        ->and($page('tenant:a'))->toMatchArray(['ongoing' => false, 'active_minutes' => '0/60'])
        ->and($page('tenant:b'))->toMatchArray(['ongoing' => true, 'active_minutes' => '1/60']);
});

it('sorts exception groups by a sortable column only', function () {
    seedExceptionGroup(str_repeat('a', 40), ['count' => 3, 'last_seen_at' => '2026-03-01 12:00:00']);
    seedExceptionGroup(str_repeat('b', 40), ['count' => 7, 'last_seen_at' => '2026-02-01 12:00:00']);
    $order = fn (string $sort) => array_column(apiWidget($this->getJson("/spyglass/api/exceptions?sort={$sort}")->assertOk()->json(), 'groups')['rows'], 'fingerprint');

    expect($order('groups:-count'))->toBe([str_repeat('b', 40), str_repeat('a', 40)])
        ->and($order('groups:count'))->toBe([str_repeat('a', 40), str_repeat('b', 40)])
        ->and($order('groups:message'))->toBe([str_repeat('a', 40), str_repeat('b', 40)])
        ->and($order('other:-count'))->toBe([str_repeat('a', 40), str_repeat('b', 40)]);
});

it('shows an exception group with its sources and occurrences', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint);
    DB::table(Sources::GROUPS)->insert(['kind' => 'exception', 'signature' => $fingerprint, 'source_type' => 'job', 'source_hash' => sha1('A'), 'source' => 'A', 'count' => 3, 'last_seen_at' => '2026-03-01 12:00:00']);
    DB::table(Sources::ENTRIES)->insert([
        'kind' => 'exception', 'signature' => $fingerprint, 'recorded_at' => '2026-03-01 12:00:00', 'message' => 'Boom',
        'body' => '[{"file":"app/Foo.php","line":12,"function":"handle"}]', 'source_type' => 'job', 'source' => 'A',
    ]);

    $page = $this->getJson("/spyglass/api/exceptions/{$fingerprint}")->assertOk()->json();

    expect(apiWidget($page, 'group')['actions'])->toBe([['key' => 'resolve', 'label' => 'Resolve', 'url' => "exceptions/{$fingerprint}/resolve"]])
        ->and(apiWidget($page, 'sources')['rows'][0])->toMatchArray(['source_type' => 'job', 'source' => 'A', 'count' => 3])
        ->and(apiWidget($page, 'occurrences')['rows'][0]['trace'])->toBe([['file' => 'app/Foo.php', 'line' => 12, 'function' => 'handle']])
        ->and(array_column(apiWidget($page, 'occurrences')['columns'], 'key'))->not->toContain('context', 'trace')
        ->and(array_column(apiWidget($page, 'occurrences')['expand'], 'key'))->toBe(['context', 'trace']);

    $this->getJson('/spyglass/api/exceptions/'.str_repeat('f', 40))->assertNotFound();
});

it('keeps the scope from the list to the group, which it resolves in every scope', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['count' => 5], ['tenant:a', 'tenant:b']);
    DB::table(Sources::ENTRIES)->where('scope', 'tenant:b')->update(['message' => 'In b']);

    $list = $this->getJson('/spyglass/api/exceptions?scope=tenant:a')->assertOk()->json();
    $page = $this->getJson("/spyglass/api/exceptions/{$fingerprint}?scope=tenant:a")->assertOk()->json();

    expect(apiWidget($list, 'groups'))->toMatchArray(['link' => 'exceptions/{fingerprint}?scope=tenant%3Aa', 'note' => ExceptionsController::SCOPED_NOTE])
        ->and(apiWidget($list, 'groups')['rows'][0])->toMatchArray(['count' => 1, 'message' => 'Boom'])
        ->and($page['filters'][0])->toMatchArray(['key' => 'scope', 'value' => 'tenant:a'])
        ->and(apiWidget($page, 'group'))->toMatchArray(['note' => ExceptionsController::SCOPED_NOTE])
        ->and(apiWidget($page, 'group')['actions'][0]['label'])->toBe('Resolve in every scope')
        ->and(collect(apiWidget($page, 'group')['items'])->firstWhere('key', 'count')['value'])->toBe(1)
        ->and(apiWidget($page, 'occurrences'))->toMatchArray(['filters' => ['scope']])
        ->and(apiWidget($page, 'group')['filters'])->toBe(['scope'])
        ->and(array_column(apiWidget($page, 'occurrences')['rows'], 'message'))->toBe(['Boom'])
        // Sources have no scope: the dashboard marks them as not filtered.
        ->and(apiWidget($page, 'sources')['filters'])->toBe([]);

    $unscoped = $this->getJson("/spyglass/api/exceptions/{$fingerprint}")->assertOk()->json();

    expect(apiWidget($this->getJson('/spyglass/api/exceptions')->json(), 'groups'))->not->toHaveKey('note')
        ->and(apiWidget($unscoped, 'group'))->not->toHaveKey('note')
        ->and(apiWidget($unscoped, 'group')['actions'][0]['label'])->toBe('Resolve')
        ->and(apiWidget($unscoped, 'occurrences')['rows'])->toHaveCount(2);

    $elsewhere = $this->getJson("/spyglass/api/exceptions/{$fingerprint}?scope=tenant:c")->assertOk()->json();

    expect(collect(apiWidget($elsewhere, 'group')['items'])->firstWhere('key', 'count')['value'])->toBe(0)
        ->and(apiWidget($elsewhere, 'occurrences')['rows'])->toBe([]);
});

it('resolves and reopens an exception group', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint);

    $this->postJson("/spyglass/api/exceptions/{$fingerprint}/resolve")->assertNoContent();
    $this->postJson("/spyglass/api/exceptions/{$fingerprint}/resolve")->assertNoContent();

    expect(DB::table(Sources::GROUPS)->value('resolved_at'))->not->toBeNull()
        ->and(apiWidget($this->getJson("/spyglass/api/exceptions/{$fingerprint}")->json(), 'group')['actions'][0]['key'])->toBe('reopen');

    $this->postJson("/spyglass/api/exceptions/{$fingerprint}/reopen")->assertNoContent();

    expect(DB::table(Sources::GROUPS)->value('resolved_at'))->toBeNull();

    $this->postJson('/spyglass/api/exceptions/'.str_repeat('f', 40).'/resolve')->assertNotFound();
    $this->postJson('/spyglass/api/exceptions/'.str_repeat('f', 40).'/reopen')->assertNotFound();
});

it('describes logs and shows an entry with its sources', function () {
    Date::setTestNow('2026-03-01 12:30:00');
    $error = apiLogEntry('error', 'Disk full', '{"disk":"local"}');
    $warning = apiLogEntry('warning', 'Slow', '{"ms":', '2026-03-01 11:00:00');
    DB::table(Sources::GROUPS)->insert(['kind' => 'log', 'signature' => LogsModule::signature('error', 'Disk full'), 'source_type' => 'command', 'source_hash' => sha1('backup'), 'source' => 'backup', 'count' => 7, 'last_seen_at' => '2026-03-01 12:00:00']);

    $entries = apiWidget($this->getJson('/spyglass/api/logs')->assertOk()->json(), 'entries');

    expect($entries['link'])->toBe('logs/{id}')
        ->and(array_column($entries['rows'], 'message'))->toBe(['Disk full', 'Slow'])
        ->and($entries['rows'][0])->not->toHaveKeys(['log_context', 'context'])
        ->and(collect($entries['columns'])->firstWhere('key', 'level')['tones'])->toMatchArray(['error' => 'error', 'warning' => 'warning', 'info' => 'info'])
        ->and(array_column(apiWidget($this->getJson('/spyglass/api/logs?level=warning')->json(), 'entries')['rows'], 'message'))->toBe(['Slow']);

    $page = $this->getJson("/spyglass/api/logs/{$error}")->assertOk()->json();

    expect(apiItems($page, 'entry'))->toMatchArray(['log_context' => ['disk' => 'local'], 'context' => ['tenant' => 'a']])
        ->and(apiWidget($page, 'sources')['rows'][0])->toMatchArray(['source' => 'backup', 'count' => 7]);

    // A context cut at its length limit is shown as stored.
    expect(apiItems($this->getJson("/spyglass/api/logs/{$warning}")->json(), 'entry')['log_context'])->toBe('{"ms":');

    $this->getJson('/spyglass/api/logs/999')->assertNotFound();
});

it('describes health checks, with the unit of each measure', function () {
    $checks = collect(apiWidget($this->getJson('/spyglass/api/health')->assertOk()->json(), 'checks')['rows']);

    $value = fn (string $prefix) => $checks->first(fn (array $check) => str_starts_with($check['label'], $prefix))['value'] ?? null;

    expect($checks->firstWhere('label', 'Environment'))->toMatchArray(['status' => 'info', 'value' => 'testing'])
        ->and($checks->firstWhere('label', 'Database '.config('database.default'))['status'] ?? null)->toBe('ok')
        ->and($value('Database '))->toMatch('/^\d+(\.\d)? ms$/')
        ->and($value('Cache '))->toMatch('/^\d+(\.\d)? ms$/')
        ->and($value('Queue '))->toBe('0 pending');
});

it('lists the health checks of a custom module after the built-in ones', function () {
    config()->set('spyglass.modules.'.CheckedModule::class, ['enabled' => true]);
    CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => Result::warning(3, 'Slow gateway.'), 'ms')];

    $rows = apiWidget($this->getJson('/spyglass/api/health')->assertOk()->json(), 'checks')['rows'];

    expect(end($rows))->toMatchArray(['label' => 'Payments', 'status' => 'warning', 'value' => '3 ms', 'message' => 'Slow gateway.']);
});

it('suggests known values for the free text filters', function () {
    Spyglass::resolveScopeLabelsUsing(fn (array $scopes) => array_combine($scopes, array_map(strtoupper(...), $scopes)));
    Date::setTestNow('2026-01-01 12:04:00');
    DB::table(QueueModule::AGGREGATES)->insert(['bucket' => '2026-01-01 11:00:00', 'connection' => 'database', 'queue' => 'emails', 'job' => 'A', 'processed' => 1]);
    DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => 'u-1', 'connection' => 'database', 'queue' => 'emails', 'job' => 'A', 'attempts' => 1,
        'exception_class' => 'E', 'fingerprint' => str_repeat('a', 40), 'failed_at' => '2026-01-01 11:00:00', 'scope' => 'tenant:acme',
    ]);
    seedExceptionGroup(str_repeat('a', 40), scopes: ['tenant:acme']);
    apiLogEntry('error', 'Disk full');

    $suggestions = fn (string $uri) => collect($this->getJson($uri)->assertOk()->json('filters'))->pluck('suggestions', 'key')->all();

    expect($suggestions('/spyglass/api/queue'))->toMatchArray([
        'range' => null,
        'queue' => [['value' => 'emails', 'label' => 'emails']],
        'job' => [['value' => 'A', 'label' => 'A']],
        'scope' => [['value' => 'tenant:acme', 'label' => 'TENANT:ACME']],
    ])
        ->and($suggestions('/spyglass/api/exceptions'))->toMatchArray([
            'class' => [['value' => RuntimeException::class, 'label' => RuntimeException::class]],
            'scope' => [['value' => 'tenant:acme', 'label' => 'TENANT:ACME']],
        ])
        ->and($suggestions('/spyglass/api/logs'))->toMatchArray(['scope' => []]);
});

it('counts recorded exceptions and log entries per hour, with every hour present', function () {
    Date::setTestNow('2026-03-01 12:30:00');
    apiLogEntry('error', 'Disk full', at: '2026-03-01 12:10:00');
    apiLogEntry('critical', 'Disk gone', at: '2026-03-01 12:20:00');
    apiLogEntry('warning', 'Slow', at: '2026-03-01 10:59:59');
    apiLogEntry('warning', 'Too old', at: '2026-02-27 12:00:00');

    $chart = apiWidget($this->getJson('/spyglass/api/logs')->assertOk()->json(), 'recorded');

    expect($chart)->toMatchArray(['style' => 'bars', 'filters' => ['range', 'level', 'scope']])
        ->and($chart['step'])->toBe(3600)
        // From the hour holding the moment a day ago, so the range never cuts its oldest bucket.
        ->and($chart['points'])->toHaveCount(25)
        ->and($chart['points'][0]['bucket'])->toBe('2026-02-28T12:00:00.000Z')
        ->and($chart['points'][23])->toBe(['bucket' => '2026-03-01T11:00:00.000Z', 'error' => 0, 'warning' => 0, 'info' => 0])
        ->and($chart['points'][22])->toMatchArray(['warning' => 1])
        ->and($chart['points'][24])->toMatchArray(['error' => 2, 'warning' => 0]);

    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, scopes: ['tenant:a', 'tenant:b']);
    $total = fn (string $query) => array_sum(array_column(apiWidget($this->getJson("/spyglass/api/exceptions?range=7d{$query}")->assertOk()->json(), 'recorded')['points'], 'count'));

    expect(apiWidget($this->getJson('/spyglass/api/exceptions?range=7d')->json(), 'recorded')['points'])->toHaveCount(169)
        ->and($total(''))->toBe(2)
        ->and($total('&scope=tenant:a'))->toBe(1)
        ->and($total('&class='.RuntimeException::class))->toBe(2)
        ->and($total('&class=Missing'))->toBe(0);
});

it('counts entries per hour when the application uses immutable dates', function () {
    Date::use(CarbonImmutable::class);

    try {
        Date::setTestNow('2026-03-01 12:30:00');
        apiLogEntry('error', 'Disk full', at: '2026-03-01 12:10:00');

        expect(apiWidget($this->getJson('/spyglass/api/logs')->assertOk()->json(), 'recorded')['points'])->toHaveCount(25);
    } finally {
        Date::useDefault();
    }
});

it('shows the average duration per attempt and the max duration of the queue', function () {
    Date::setTestNow('2026-01-01 12:04:00');
    DB::table(QueueModule::AGGREGATES)->insert([
        ['bucket' => '2026-01-01 11:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'queued' => 9, 'processed' => 3, 'failed' => 1, 'duration_sum' => 400, 'duration_max' => 250],
    ]);

    $page = $this->getJson('/spyglass/api/queue?range=1h')->assertOk()->json();

    // Queued jobs have no duration: 400 ms over 4 attempts.
    expect(apiWidget($page, 'duration'))->toMatchArray(['value' => 100, 'format' => 'duration', 'detail' => ['label' => 'Max', 'value' => 250]])
        ->and(apiWidget($this->getJson('/spyglass/api/queue?range=1h&job=Missing')->json(), 'duration'))->toMatchArray(['value' => null, 'detail' => ['label' => 'Max', 'value' => null]]);
});

it('sums the queue over 7 days into regular 30-minute buckets that add up to the cards', function () {
    Date::setTestNow('2026-01-08 12:04:00');
    // The application timezone does not move buckets: they are UTC.
    config(['app.timezone' => 'Europe/Rome']);
    date_default_timezone_set('Europe/Rome');

    try {
        DB::table(QueueModule::AGGREGATES)->insert([
            ['bucket' => '2026-01-01 12:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'processed' => 1],
            ['bucket' => '2026-01-05 09:25:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'processed' => 2],
            ['bucket' => '2026-01-05 09:05:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'B', 'processed' => 3],
            ['bucket' => '2026-01-08 12:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'processed' => 4],
        ]);

        $page = $this->getJson('/spyglass/api/queue?range=7d')->assertOk()->json();
        $points = collect(apiWidget($page, 'throughput')['points']);
        $times = $points->map(fn (array $point) => strtotime($point['bucket']));

        expect(apiWidget($page, 'throughput')['step'])->toBe(1800)
            ->and($times->sliding(2)->every(fn ($pair) => $pair->last() - $pair->first() === 1800))->toBeTrue()
            ->and($points->firstWhere('bucket', '2026-01-05T09:00:00.000Z')['processed'])->toBe(5)
            ->and($points->sum('processed'))->toBe(apiWidget($page, 'processed')['value']);
    } finally {
        date_default_timezone_set('UTC');
    }
});

it('counts released and timed out attempts as retried', function () {
    $this->travelTo('2026-01-01 12:00:00');
    DB::table(QueueModule::AGGREGATES)->insert([
        ['bucket' => '2026-01-01 11:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'A', 'released' => 4, 'timed_out' => 1],
    ]);

    $page = $this->getJson('/spyglass/api/queue?range=1h')->assertOk()->json();

    expect(apiWidgets($page)->where('type', 'metric')->pluck('key')->all())->toBe(['queued', 'pending', 'processed', 'failed', 'retried', 'duration'])
        ->and(apiWidget($page, 'retried'))->toMatchArray(['value' => 5, 'detail' => ['label' => 'Timed out', 'value' => 1]]);
});

it('shows jobs by their short class name', function () {
    $this->travelTo('2026-01-01 12:00:00');
    DB::table(QueueModule::AGGREGATES)->insert([
        ['bucket' => '2026-01-01 11:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'App\\Jobs\\ReportJob', 'processed' => 1],
        ['bucket' => '2026-01-01 11:00:00', 'connection' => 'database', 'queue' => 'default', 'job' => 'Closure (routes/console.php:3)', 'processed' => 1],
    ]);

    $page = $this->getJson('/spyglass/api/queue?range=1h')->assertOk()->json();

    expect(collect(apiWidget($page, 'jobs')['rows'])->pluck('job')->sortBy('label')->values()->all())->toBe([
        ['label' => 'Closure (routes/console.php:3)', 'url' => 'queue?range=1h&job=Closure+%28routes%2Fconsole.php%3A3%29'],
        ['label' => 'ReportJob', 'url' => 'queue?range=1h&job=App%5CJobs%5CReportJob', 'title' => 'App\\Jobs\\ReportJob'],
    ])
        ->and(collect($page['filters'])->firstWhere('key', 'job')['suggestions'])->toContain(['value' => 'App\\Jobs\\ReportJob', 'label' => 'ReportJob']);
});

/**
 * The read routes that answer `?format=agent`.
 *
 * @return list<Route>
 */
function agentRoutes(): array
{
    return array_values(array_filter(apiRoutes(), fn (Route $route) => in_array($route->getName(), [
        'spyglass.api.overview', 'spyglass.api.exceptions', 'spyglass.api.exceptions.show', 'spyglass.api.queue',
        'spyglass.api.queue.failed-jobs.show', 'spyglass.api.schedule', 'spyglass.api.schedule.show', 'spyglass.api.logs',
        'spyglass.api.request-traces', 'spyglass.api.request-traces.show',
    ], true)));
}

function apiFailedJobRow(string $uuid, array $values = []): void
{
    DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'job' => QueueJob::class, 'attempts' => 1,
        'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'failed_at' => '2026-03-01 11:00:00',
        'context' => '{"tenant":"acme"}', ...$values,
    ]);
}

it('denies the agent format without authorization', function () {
    Spyglass::auth(fn () => false);

    expect(agentRoutes())->toHaveCount(10);

    foreach (agentRoutes() as $route) {
        $this->getJson(apiRequest($route)[1].'?format=agent')->assertForbidden();
        $this->get(apiRequest($route)[1].'?format=agent-markdown')->assertForbidden();
    }
});

it('answers the agent format with 404 for a disabled module', function (string $module) {
    config([moduleKey($module).'.enabled' => false]);

    $routes = array_filter(agentRoutes(), fn (Route $route) => explode('.', (string) $route->getName())[2] === $module);

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        $this->getJson(apiRequest($route)[1].'?format=agent')->assertNotFound();
    }

    expect(array_keys($this->getJson('/spyglass/api/overview?format=agent')->assertOk()->json('modules')))->not->toContain($module);
})->with(['schedule', 'queue', 'exceptions', 'logs']);

it('answers the status report on the overview', function () {
    Date::setTestNow('2026-03-02 12:00:30');
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-02 10:00:00']);

    $status = $this->getJson('/spyglass/api/overview?format=agent')->assertOk()->json();

    expect($status['since'])->toBe('2026-03-01T12:00:30Z')
        ->and(array_keys($status['modules']))->toBe(['logs', 'exceptions', 'schedule', 'queue', 'health'])
        ->and($status['modules']['exceptions'])->toMatchArray(['count' => 1])->not->toHaveKey('next')
        ->and($this->getJson('/spyglass/api/overview?format=agent&since=7d')->json('since'))->toBe('2026-02-23T12:00:30Z');
});

it('answers exception reports with the options of the console commands, scope included', function () {
    Date::setTestNow('2026-03-02 12:00:30');
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, ['last_seen_at' => '2026-03-02 10:00:00'], ['tenant:a', 'tenant:b']);
    seedExceptionGroup(str_repeat('b', 40), ['last_seen_at' => '2026-03-02 09:00:00', 'resolved_at' => '2026-03-02 11:00:00']);
    DB::table(Sources::ENTRIES)->update(['recorded_at' => '2026-03-02 10:00:00']);
    DB::table(Sources::ENTRIES)->where('scope', 'tenant:b')->update(['message' => 'In b']);

    $all = $this->getJson('/spyglass/api/exceptions?format=agent')->assertOk()->json();
    $unresolved = $this->getJson('/spyglass/api/exceptions?format=agent&unresolved=1&limit=1')->assertOk()->json();
    $scoped = $this->getJson("/spyglass/api/exceptions/{$fingerprint}?format=agent&scope=tenant:a")->assertOk()->json();

    expect(array_column($all['items'], 'fingerprint'))->toBe([$fingerprint, str_repeat('b', 40)])
        ->and($unresolved)->toMatchArray(['has_more' => false, 'scope' => null])
        ->and(array_column($unresolved['items'], 'fingerprint'))->toBe([$fingerprint])
        ->and($scoped)->toMatchArray(['fingerprint' => $fingerprint, 'scope' => 'tenant:a', 'count' => 1])
        ->and(array_column($scoped['occurrences'], 'scope'))->toBe(['tenant:a'])
        ->and($this->getJson('/spyglass/api/exceptions?format=agent&scope=tenant:b')->json('items.0.message'))->toBe('In b');

    $this->getJson('/spyglass/api/exceptions/'.str_repeat('f', 40).'?format=agent')->assertNotFound();
});

it('answers failed job reports without their payload', function () {
    Date::setTestNow('2026-03-01 12:00:00');
    $uuid = apiFailJob();
    apiFailedJobRow($uuid);

    $list = $this->getJson('/spyglass/api/queue?format=agent')->assertOk()->json();
    $job = $this->getJson("/spyglass/api/queue/failed-jobs/{$uuid}?format=agent")->assertOk()->json();

    expect($list)->toMatchArray(['total' => 1])
        ->and($list['items'][0])->toMatchArray(['uuid' => $uuid, 'failed_at' => '2026-03-01T11:00:00Z'])
        ->and($job)->toMatchArray(['uuid' => $uuid, 'context' => ['tenant' => 'acme']])
        ->and($job)->not->toHaveKey('payload')
        ->and(json_encode($job))->not->toContain('"payload"')
        ->and($this->getJson('/spyglass/api/queue?format=agent&scope=tenant:x')->json('total'))->toBe(0);

    $this->getJson('/spyglass/api/queue/failed-jobs/missing?format=agent')->assertNotFound();
});

it('answers schedule and log reports', function () {
    Date::setTestNow('2026-03-01 12:30:00');
    apiTask('inspire');
    apiTask('backup');
    DB::table(ScheduleModule::RUNS)->insert([
        ['id' => (string) Str::ulid(), 'task' => sha1('inspire'), 'started_at' => '2026-03-01 12:00:00', 'status' => 'failed', 'exit_code' => 1, 'host' => 'web-1', 'output' => 'Mailer down'],
        ['id' => (string) Str::ulid(), 'task' => sha1('backup'), 'started_at' => '2026-03-01 12:30:00', 'status' => 'success', 'exit_code' => 0, 'host' => 'web-1', 'output' => null],
    ]);
    apiLogEntry('error', 'Disk full');
    apiLogEntry('info', 'Hello', at: '2026-03-01 11:00:00');

    $failing = $this->getJson('/spyglass/api/schedule?format=agent&failed=1')->assertOk()->json();
    $task = $this->getJson('/spyglass/api/schedule/'.sha1('inspire').'?format=agent')->assertOk()->json();

    expect(array_column($this->getJson('/spyglass/api/schedule?format=agent')->json('items'), 'label'))->toBe(['backup', 'inspire'])
        ->and(array_column($failing['items'], 'label'))->toContain('inspire')->not->toContain('backup')
        ->and($task['last_failed_run'])->toMatchArray(['status' => 'failed', 'output_tail' => 'Mailer down', 'started_at' => '2026-03-01T12:00:00Z'])
        ->and(array_column($this->getJson('/spyglass/api/logs?format=agent')->json('items'), 'message'))->toBe(['Disk full'])
        ->and(array_column($this->getJson('/spyglass/api/logs?format=agent&level=debug')->json('items'), 'message'))->toBe(['Disk full', 'Hello']);

    // Options an endpoint does not take are ignored, not validated.
    $this->getJson('/spyglass/api/schedule?format=agent&since=bogus')->assertOk();
    $this->getJson('/spyglass/api/overview?format=agent&limit=0')->assertOk();
    $this->getJson('/spyglass/api/schedule/missing?format=agent')->assertNotFound();
});

it('rejects invalid agent options', function (string $query, string $error) {
    $this->getJson("/spyglass/api/logs?{$query}")->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    ['format=xml', 'format'],
    ['format=agent&since=soon', 'since'],
    ['format=agent&limit=101', 'limit'],
    ['format=agent&limit=0', 'limit'],
    ['format=agent&level=loud', 'level'],
    ['format=agent&scope[]=a', 'scope'],
]);

it('offers the Markdown of the exception, failed job and failing task as a prompt', function () {
    $fingerprint = str_repeat('a', 40);
    seedExceptionGroup($fingerprint, [], ['tenant:a', 'tenant:b']);
    DB::table(Sources::ENTRIES)->where('scope', 'tenant:b')->update(['message' => 'In b']);
    $uuid = apiFailJob();
    apiFailedJobRow($uuid);
    apiTask('inspire');
    apiTask('backup');
    DB::table(ScheduleModule::RUNS)->insert([
        ['id' => (string) Str::ulid(), 'task' => sha1('inspire'), 'started_at' => '2026-03-01 12:00:00', 'status' => 'interrupted', 'exit_code' => null, 'host' => 'web-1', 'output' => null],
        ['id' => (string) Str::ulid(), 'task' => sha1('backup'), 'started_at' => '2026-03-01 12:00:00', 'status' => 'success', 'exit_code' => 0, 'host' => 'web-1', 'output' => null],
    ]);

    $prompt = fn (string $path, string $widget) => apiWidget($this->getJson("/spyglass/api/{$path}")->assertOk()->json(), $widget)['prompt'] ?? null;

    expect($prompt("exceptions/{$fingerprint}", 'group'))->toBe("exceptions/{$fingerprint}?format=agent-markdown")
        ->and($prompt("exceptions/{$fingerprint}?scope=tenant:a", 'group'))->toBe("exceptions/{$fingerprint}?scope=tenant%3Aa&format=agent-markdown")
        ->and($prompt("queue/failed-jobs/{$uuid}", 'job'))->toBe("queue/failed-jobs/{$uuid}?format=agent-markdown")
        ->and($prompt('queue/failed-jobs/'.apiFailJob(), 'job'))->toBeNull()
        ->and($prompt('schedule/'.sha1('inspire'), 'task'))->toBe('schedule/'.sha1('inspire').'?format=agent-markdown')
        ->and($prompt('schedule/'.sha1('backup'), 'task'))->toBeNull();

    $markdown = $this->get("/spyglass/api/exceptions/{$fingerprint}?scope=tenant:a&format=agent-markdown")->assertOk();

    expect($markdown->headers->get('Content-Type'))->toBe('text/markdown; charset=utf-8')
        ->and($markdown->getContent())->toStartWith("# Exception\n")->toContain("- fingerprint: `{$fingerprint}`", '- scope: `tenant:a`')->not->toContain('In b')
        ->and($this->get("/spyglass/api/queue/failed-jobs/{$uuid}?format=agent-markdown")->assertOk()->getContent())->toStartWith("# Failed job\n")->toContain($uuid)->not->toContain('payload')->not->toContain('spyglass:retry')
        ->and($this->get('/spyglass/api/schedule/'.sha1('inspire').'?format=agent-markdown')->assertOk()->getContent())->toStartWith("# Scheduled task\n")->toContain('status: interrupted');

    $this->getJson('/spyglass/api/exceptions/'.str_repeat('f', 40).'?format=agent-markdown')->assertNotFound();
});
