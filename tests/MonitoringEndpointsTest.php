<?php

use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\Health\Advisories;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Health\SharedChecks;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Tests\Fixtures\CheckedModule;
use Keepsuit\Spyglass\Tests\Fixtures\MeteredModule;
use Keepsuit\Spyglass\Tests\Fixtures\QueueJob;
use Keepsuit\Spyglass\Tests\Fixtures\WithMonitoringEndpoints;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(WithMonitoringEndpoints::class);

function routeMatches(Application $app, string $uri): bool
{
    try {
        $app['router']->getRoutes()->match(Request::create($uri));

        return true;
    } catch (NotFoundHttpException) {
        return false;
    }
}

describe('health', function () {
    it('is not registered unless enabled, not even as a dashboard page', function () {
        $app = $this->bootApplication(['spyglass.monitoring.health.enabled' => false, 'spyglass.monitoring.metrics.enabled' => false]);

        expect(routeMatches($app, '/spyglass/monitoring/health'))->toBeFalse()
            ->and(routeMatches($app, '/spyglass/monitoring/metrics'))->toBeFalse()
            ->and(routeMatches($app, '/spyglass/health'))->toBeTrue();
    });

    it('requires its token, as a bearer token or a query parameter', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();

        $this->getJson('/spyglass/monitoring/health')->assertUnauthorized();
        $this->getJson('/spyglass/monitoring/health?token=wrong')->assertUnauthorized();
        $this->getJson('/spyglass/monitoring/health?token[]=health-secret')->assertUnauthorized();
        $this->getJson('/spyglass/monitoring/health', ['Authorization' => 'Bearer metrics-secret'])->assertUnauthorized();

        $this->getJson('/spyglass/monitoring/health', ['Authorization' => 'Bearer health-secret'])->assertOk()->assertExactJson(['status' => 'ok', 'failing' => []]);
        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();
    });

    it('answers 404 once disabled, even from cached routes', function () {
        config()->set('spyglass.monitoring.health.enabled', false);

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertNotFound();
    });

    it('goes through no session, gate or dashboard middleware', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        $route = app('router')->getRoutes()->getByName('spyglass.monitoring.health');

        expect($route->gatherMiddleware())->toBe([]);
        $this->get('/spyglass/monitoring/health?token=health-secret')->assertOk()->assertCookieMissing(config('session.cookie'));
    });

    it('fails while the scheduler heartbeat is unknown or late', function () {
        $this->freezeSecond();

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertStatus(503)
            ->assertExactJson(['status' => 'failing', 'failing' => [['key' => 'scheduler', 'status' => 'unknown']]]);

        $this->artisan('spyglass:monitor')->assertSuccessful();
        $this->travel(300)->seconds();

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();

        $this->travel(1)->seconds();

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertStatus(503)
            ->assertExactJson(['status' => 'failing', 'failing' => [['key' => 'scheduler', 'status' => 'late']]]);

        config()->set('spyglass.monitoring.health.scheduler_late_after', 600);

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();
    });

    it('waits for two runs of a monitor scheduled less often', function () {
        config()->set('spyglass.schedule_monitor', 10);
        $this->freezeSecond();
        $this->artisan('spyglass:monitor')->assertSuccessful();
        $this->travel(1230)->seconds();

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();

        $this->travel(1)->seconds();

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertStatus(503);
    });

    it('does not fail for security advisories', function () {
        config()->set('spyglass.modules.'.HealthModule::class.'.advisories.enabled', true);
        config()->set('spyglass.modules.'.HealthModule::class.'.connections', null);
        Http::fake([Advisories::URL => Http::response(['advisories' => ['composer/semver' => [
            ['advisoryId' => 'PKSA-aaaa', 'title' => 'Everything', 'affectedVersions' => '>=0.0.1', 'cve' => null],
        ]]])]);
        $this->artisan('spyglass:advisories')->assertSuccessful();
        $this->artisan('spyglass:monitor')->assertSuccessful();

        expect(collect(app(HealthQueries::class)->checks())->firstWhere('key', 'advisories'))->toMatchArray(['status' => 'warning', 'value' => 1]);
        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();
    });

    it('fails with the health checks in error, without their message', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        config()->set('app.debug', true);
        app()['env'] = 'production';

        try {
            $response = $this->getJson('/spyglass/monitoring/health?token=health-secret');
        } finally {
            // Rolling back migrations asks for confirmation in production.
            app()['env'] = 'testing';
        }

        $response->assertStatus(503)->assertExactJson(['status' => 'failing', 'failing' => [['key' => 'debug', 'status' => 'error']]]);
        expect($response->getContent())->not->toContain('APP_DEBUG');
    });

    it('fails without detail when the storage does not answer', function () {
        $this->dropTable(Sources::GROUPS);

        $response = $this->getJson('/spyglass/monitoring/health?token=health-secret');

        $response->assertStatus(503)->assertJsonPath('failing.0', ['key' => 'scheduler', 'status' => 'unavailable']);
        expect($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });

    it('substitutes a check key that is not UTF-8 rather than failing to encode the answer', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        $checks = Mockery::mock(HealthQueries::class);
        $checks->shouldReceive('checks')->andReturn([['key' => "queue:database:bad\xff", 'label' => 'Queue', 'status' => 'error', 'value' => null, 'message' => null]]);
        app()->instance(HealthQueries::class, $checks);

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertStatus(503)
            ->assertExactJson(['status' => 'failing', 'failing' => [['key' => "queue:database:bad\u{FFFD}", 'status' => 'error']]]);
    });

    it('keeps a broken module list from reaching the exception page', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        config()->set('app.debug', true);
        config()->set('spyglass.modules.App\\Missing', ['enabled' => true]);

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertStatus(503)
            ->assertExactJson(['status' => 'failing', 'failing' => [['key' => 'health', 'status' => 'unavailable']]]);
        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()
            ->assertSee('spyglass_scheduler_heartbeat_age_seconds 0');
        $this->spyglassErrors = [];
    });

    it('fails without detail when the health checks throw', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        app()->instance(HealthQueries::class, Mockery::mock(HealthQueries::class)->shouldReceive('checks')->andThrow(new RuntimeException('secret detail'))->getMock());
        config()->set('app.debug', true);

        $response = $this->getJson('/spyglass/monitoring/health?token=health-secret');

        $response->assertStatus(503)->assertExactJson(['status' => 'failing', 'failing' => [['key' => 'health', 'status' => 'unavailable']]]);
        expect($response->getContent())->not->toContain('secret detail');
        $this->spyglassErrors = [];
    });
});

describe('metrics', function () {
    it('requires its token as a bearer token', function () {
        $this->get('/spyglass/monitoring/metrics')->assertUnauthorized();
        $this->get('/spyglass/monitoring/metrics?token=metrics-secret')->assertUnauthorized();
        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer health-secret'])->assertUnauthorized();

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()
            ->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');
    });

    it('exposes the heartbeats, unresolved exception groups, failed jobs, failing tasks and health checks', function () {
        Date::setTestNow('2026-03-01 12:00:00');
        config()->set('app.debug', false);
        Queue::connection('database')->push(new QueueJob);
        insertQueueAggregates(['bucket' => '2026-03-01 12:00:00', 'connection' => 'sync', 'queue' => 'default', 'job' => 'A', 'queued' => 1]);
        $this->artisan('spyglass:monitor')->assertSuccessful();
        seedExceptionGroup(str_repeat('a', 40));
        seedExceptionGroup(str_repeat('b', 40), ['resolved_at' => '2026-03-01 09:00:00']);
        seedExceptionGroup(str_repeat('c', 40), ['resolved_at' => '2026-03-01 11:00:00']);
        metricsFailedJob('one');
        metricsFailedJob('two');
        metricsTask('reports:send', 'success');
        metricsTask('backup:run', 'failed');
        Date::setTestNow('2026-03-01 12:00:42');

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->toStartWith(<<<'TEXT'
            # HELP spyglass_scheduler_heartbeat_age_seconds Seconds since the last run of spyglass:monitor. Absent when it never ran.
            # TYPE spyglass_scheduler_heartbeat_age_seconds gauge
            spyglass_scheduler_heartbeat_age_seconds 42

            TEXT)
            ->toContain("# TYPE spyglass_queue_oldest_pending_job_age_seconds gauge\nspyglass_queue_oldest_pending_job_age_seconds{connection=\"database\",queue=\"default\"} 42\n# HELP")
            ->toContain("spyglass_queue_oldest_pending_job_age_available{connection=\"database\",queue=\"default\"} 1\nspyglass_queue_oldest_pending_job_age_available{connection=\"sync\",queue=\"default\"} 0\n")
            ->toContain("# TYPE spyglass_queue_failed_jobs gauge\nspyglass_queue_failed_jobs 2\n")
            ->toContain("# TYPE spyglass_exception_groups_unresolved gauge\nspyglass_exception_groups_unresolved 2\n")
            ->toContain("# TYPE spyglass_schedule_tasks_failing gauge\nspyglass_schedule_tasks_failing 1\n")
            ->toContain("spyglass_health_check_status{check=\"debug\",status=\"ok\"} 1\nspyglass_health_check_status{check=\"debug\",status=\"info\"} 0\nspyglass_health_check_status{check=\"debug\",status=\"warning\"} 0\nspyglass_health_check_status{check=\"debug\",status=\"error\"} 0\n")
            ->toContain("spyglass_health_check_status{check=\"environment\",status=\"ok\"} 0\nspyglass_health_check_status{check=\"environment\",status=\"info\"} 1\n")
            ->toEndWith("\n");
    });

    it('leaves out a metric it cannot read, and the metrics of a disabled module', function () {
        // The heartbeat and the exception groups share it.
        $this->dropTable(Sources::GROUPS);
        config()->set(moduleKey('schedule').'.enabled', false);

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->not->toContain('spyglass_scheduler_heartbeat_age_seconds')
            ->not->toContain('spyglass_exception_groups_unresolved')
            ->not->toContain('spyglass_schedule_tasks_failing')
            ->toContain('spyglass_queue_failed_jobs 0')
            ->toContain('spyglass_health_check_status{');
        // One report for the request: they are throttled to one a minute.
        expect(array_map(fn ($e) => $e->message, $this->spyglassErrors))->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not read the scheduler heartbeat, exceptions metrics');
        $this->spyglassErrors = [];
    });

    it('exposes the failed jobs when the queue ages cannot be read, and the reverse', function () {
        $this->mock(QueueQueries::class, function ($queries) {
            $queries->shouldReceive('heartbeats')->andThrow(new RuntimeException('Aggregates down'));
            $queries->shouldReceive('countFailedJobs')->andReturn(3);
        });

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee("# TYPE spyglass_queue_failed_jobs gauge\nspyglass_queue_failed_jobs 3\n", escape: false)
            ->assertDontSee('spyglass_queue_stuck_after_seconds');
        expect($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('Aggregates down');
        $this->spyglassErrors = [];

        $this->travel(2)->minutes();
        $this->mock(QueueQueries::class, function ($queries) {
            $queries->shouldReceive('heartbeats')->andReturn([['connection' => 'database', 'queue' => 'default', 'pending' => 0, 'oldest_pending_seconds' => 0, 'stuck_after_seconds' => 600, 'stuck' => false]]);
            $queries->shouldReceive('countFailedJobs')->andThrow(new RuntimeException('Failed jobs down'));
        });

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee('spyglass_queue_stuck_after_seconds{connection="database",queue="default"} 600', escape: false)
            ->assertDontSee('spyglass_queue_failed_jobs');
        expect($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('Failed jobs down');
        $this->spyglassErrors = [];
    });

    it('scrubs label values that are not UTF-8', function () {
        insertQueueAggregates(['bucket' => now()->toDateTimeString(), 'connection' => 'database', 'queue' => "bad\xff", 'job' => 'A', 'queued' => 1]);

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect(mb_check_encoding($body, 'UTF-8'))->toBeTrue()
            ->and($body)->toContain('queue="bad?"');
    })->skip(fn () => DB::getDriverName() !== 'sqlite', 'Only SQLite stores invalid UTF-8.');

    it('exposes the stuck threshold of each queue', function () {
        config()->set(moduleKey('queue').'.stuck_after', ['*' => 600, 'database:emails' => 60]);
        insertQueueAggregates(['bucket' => now()->toDateTimeString(), 'connection' => 'database', 'queue' => 'emails', 'job' => 'A', 'queued' => 1]);

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee("# TYPE spyglass_queue_stuck_after_seconds gauge\nspyglass_queue_stuck_after_seconds{connection=\"database\",queue=\"default\"} 600\nspyglass_queue_stuck_after_seconds{connection=\"database\",queue=\"emails\"} 60\n", escape: false);
    });

    it('reads the health checks once for concurrent requests, and live while the cache is down', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        $checks = Mockery::mock(HealthQueries::class);
        $checks->shouldReceive('checks')->once()->andReturn([['key' => 'debug', 'label' => 'Debug mode', 'status' => 'ok', 'value' => false, 'message' => null]]);
        app()->instance(HealthQueries::class, $checks);

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();
        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertSee('spyglass_health_check_status{check="debug",status="ok"} 1', escape: false);

        $checks->shouldReceive('checks')->twice()->andReturn([['key' => 'debug', 'label' => 'Debug mode', 'status' => 'error', 'value' => true, 'message' => null]]);
        Cache::extend('array', fn () => Cache::repository(new class extends ArrayStore
        {
            public function get($key)
            {
                throw new RuntimeException('Cache down');
            }

            public function put($key, $value, $seconds)
            {
                throw new RuntimeException('Cache down');
            }
        }));
        Cache::forgetDriver('array');

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertStatus(503);
        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertStatus(503);
    });

    it('shares the health checks within one host only: they are facts of the process that runs them', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        $onHost = function (string $host, string $status) {
            $checks = Mockery::mock(HealthQueries::class);
            $checks->shouldReceive('checks')->once()->andReturn([['key' => 'database:mysql', 'label' => 'Database mysql', 'status' => $status, 'value' => null, 'message' => null]]);
            app()->instance(HealthQueries::class, $checks);
            app()->bind(SharedChecks::class, fn () => new class(app(Spyglass::class), $host) extends SharedChecks
            {
                public function __construct(Spyglass $spyglass, protected string $name)
                {
                    parent::__construct($spyglass);
                }

                protected function host(): string
                {
                    return $this->name;
                }
            });
        };

        $onHost('pod-a', 'error');
        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertStatus(503);

        $onHost('pod-b', 'ok');
        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();
    });

    it('runs the health checks on every request when the host is unknown: replicas would share one cache key', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        $checks = Mockery::mock(HealthQueries::class);
        $checks->shouldReceive('checks')->twice()->andReturn([['key' => 'database:mysql', 'label' => 'Database mysql', 'status' => 'ok', 'value' => null, 'message' => null]]);
        app()->instance(HealthQueries::class, $checks);
        app()->bind(SharedChecks::class, fn () => new class(app(Spyglass::class)) extends SharedChecks
        {
            protected function host(): ?string
            {
                return null;
            }
        });

        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();
        $this->getJson('/spyglass/monitoring/health?token=health-secret')->assertOk();
    });

    it('lists a check once, whatever its labels', function () {
        config()->set(moduleKey('health').'.packages', ['Spyglass' => 'keepsuit/laravel-spyglass', 'Monitoring' => 'keepsuit/laravel-spyglass']);

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect(substr_count($body, 'spyglass_health_check_status{check="package:keepsuit/laravel-spyglass",status="info"} 1'))->toBe(1);
    });

    it('escapes label values', function () {
        insertQueueAggregates(['bucket' => now()->toDateTimeString(), 'connection' => 'database', 'queue' => "we\"ird\\q\nx", 'job' => 'A', 'queued' => 1]);

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee('spyglass_queue_oldest_pending_job_age_seconds{connection="database",queue="we\"ird\\\\q\nx"} 0', escape: false);
    });
});

describe('module health checks', function () {
    beforeEach(function () {
        config()->set('spyglass.modules.'.CheckedModule::class, ['enabled' => true]);
        CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => Result::error(message: 'Gateway secret-host down.'))];
    });

    it('fails the health endpoint and exposes the status of a custom module check, by its key only', function () {
        $this->artisan('spyglass:monitor')->assertSuccessful();

        $response = $this->getJson('/spyglass/monitoring/health?token=health-secret');

        $response->assertStatus(503)->assertExactJson(['status' => 'failing', 'failing' => [['key' => 'checked:payments', 'status' => 'error']]]);
        expect($response->getContent())->not->toContain('secret-host');
        Cache::flush();

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee("spyglass_health_check_status{check=\"checked:payments\",status=\"error\"} 1\n", escape: false);
    });
});

describe('module metrics', function () {
    beforeEach(function () {
        config()->set('spyglass.modules.'.MeteredModule::class, ['enabled' => true]);
        MeteredModule::$families = fn () => [];
        MeteredModule::$name = 'metered';
    });

    it('exposes the families of a custom module under the spyglass_ prefix', function () {
        MeteredModule::$families = fn () => [
            new Family('metered_deploys', "Deploys, by\\ \"stage\"\nper app.", [[['stage' => "pro\"d\\x\ny"], 3], [['stage' => 'staging'], 1.5]]),
            new Family('metered_up', 'Up.', [[[], 1]]),
        ];

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->toContain(<<<'TEXT'
            # HELP spyglass_metered_deploys Deploys, by\\ "stage"\nper app.
            # TYPE spyglass_metered_deploys gauge
            spyglass_metered_deploys{stage="pro\"d\\x\ny"} 3
            spyglass_metered_deploys{stage="staging"} 1.5
            # HELP spyglass_metered_up Up.
            # TYPE spyglass_metered_up gauge
            spyglass_metered_up 1

            TEXT);
    });

    it('leaves out a module whose metrics cannot be read, and renders the others', function () {
        MeteredModule::$families = fn () => throw new RuntimeException('Metered down');

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->not->toContain('spyglass_metered')
            ->toContain('spyglass_queue_failed_jobs 0')
            ->toContain('spyglass_health_check_status{');
        expect($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not read the metered metrics: Metered down');
        $this->spyglassErrors = [];
    });

    it('keeps the first family of a name and leaves out the later ones', function () {
        MeteredModule::$families = fn () => [
            new Family('queue_failed_jobs', 'Shadowing the queue module.', [[[], 99]]),
            new Family('scheduler_heartbeat_age_seconds', 'Shadowing the heartbeat.', [[[], 99]]),
            new Family('metered_up', 'Up.', [[[], 1]]),
        ];

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->toContain("# TYPE spyglass_queue_failed_jobs gauge\nspyglass_queue_failed_jobs 0\n")
            ->toContain('spyglass_metered_up 1')
            ->not->toContain(' 99')
            ->and(substr_count($body, '# TYPE spyglass_queue_failed_jobs '))->toBe(1)
            ->and(substr_count($body, '# TYPE spyglass_scheduler_heartbeat_age_seconds '))->toBe(1);
        expect($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not read the metered spyglass_queue_failed_jobs, metered spyglass_scheduler_heartbeat_age_seconds metrics: Spyglass metric family [spyglass_queue_failed_jobs] of [metered] is already exposed by [queue].');
        $this->spyglassErrors = [];
    });

    it('keeps the scheduler heartbeat name from a module while the heartbeat cannot be read', function () {
        $this->dropTable(Sources::GROUPS);
        MeteredModule::$families = fn () => [new Family('scheduler_heartbeat_age_seconds', 'Shadowing the heartbeat.', [[[], 0]])];

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->not->toContain('spyglass_scheduler_heartbeat_age_seconds');
        $this->spyglassErrors = [];
    });

    it('rejects a name, a label name or a value Prometheus would refuse, and the spyglass_ prefix', function (string $name, array $labels, mixed $value = 1) {
        expect(fn () => new Family($name, 'Help.', [[$labels, $value]]))->toThrow(InvalidArgumentException::class);
    })->with([
        'prefixed' => ['spyglass_metered_up', []],
        'dash' => ['metered-up', []],
        'leading digit' => ['1metered', []],
        'colon' => ['metered:up', []],
        'empty' => ['', []],
        'label with a dash' => ['metered_up', ['the-stage' => 'x']],
        'reserved label' => ['metered_up', ['__name__' => 'x']],
        'null value' => ['metered_up', [], null],
        'numeric string value' => ['metered_up', [], '1'],
        'null label value' => ['metered_up', ['stage' => null]],
        'array label value' => ['metered_up', ['stage' => ['x']]],
        'bool label value' => ['metered_up', ['stage' => true]],
        'int label value' => ['metered_up', ['stage' => 1]],
    ]);

    it('leaves out a module declaring an invalid name', function () {
        MeteredModule::$families = fn () => [new Family('metered-up', 'Up.', [[[], 1]])];

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->not->toContain('metered')
            ->toContain('spyglass_queue_failed_jobs 0');
        expect($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('Spyglass metric family [metered-up] must be');
        $this->spyglassErrors = [];
    });

    it('isolates a module that cannot be built', function () {
        app()->bind(MeteredModule::class, fn () => throw new RuntimeException('Cannot build'));

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->toContain('spyglass_queue_failed_jobs 0')
            ->toContain('spyglass_health_check_status{');
        expect($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not read the metered metrics: Cannot build');
        $this->spyglassErrors = [];
    });

    it('keeps the scheduler heartbeat apart from a module named scheduler', function () {
        MeteredModule::$name = 'scheduler';
        MeteredModule::$families = fn () => [new Family('scheduler_up', 'Up.', [[[], 1]])];

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee('# TYPE spyglass_scheduler_heartbeat_age_seconds gauge')
            ->assertSee('spyglass_scheduler_up 1');

        MeteredModule::$families = fn () => throw new RuntimeException('Scheduler module down');

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee('# TYPE spyglass_scheduler_heartbeat_age_seconds gauge');
        expect($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not read the scheduler metrics: Scheduler module down');
        $this->spyglassErrors = [];
    });

    it('leaves out what is not a Family', function () {
        MeteredModule::$families = fn () => [
            new class
            {
                public string $name = "fake 1\nspyglass_injected";

                public string $help = 'Fake.';

                public array $samples = [];
            },
            new Family('metered_up', 'Up.', [[[], 1]]),
        ];

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->not->toContain('injected')
            ->not->toContain('spyglass_fake')
            ->toContain('spyglass_metered_up 1');
        expect($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });

    it('lets a later family take the name of one that failed to render', function () {
        // Past the constructor's checks: a family can still fail to render.
        $broken = (new ReflectionClass(Family::class))->newInstanceWithoutConstructor();
        (fn () => [$this->name, $this->help, $this->samples] = ['metered_up', 'Broken.', [[['stage' => null], 1]]])->call($broken);
        MeteredModule::$families = fn () => [$broken, new Family('metered_up', 'Up.', [[[], 1]])];

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee("# HELP spyglass_metered_up Up.\n# TYPE spyglass_metered_up gauge\nspyglass_metered_up 1\n", escape: false)
            ->assertDontSee('Broken.');
        expect($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });

    it('keeps the full precision of a float', function () {
        MeteredModule::$families = fn () => [new Family('metered_at', 'At.', [[[], 1733568000.123456], [['v' => 'whole'], 3.0]])];

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee("spyglass_metered_at 1733568000.123456\nspyglass_metered_at{v=\"whole\"} 3.0\n", escape: false);
    });

    it('spells the special float values as Prometheus does', function () {
        MeteredModule::$families = fn () => [new Family('metered_ratio', 'Ratio.', [[['v' => 'nan'], NAN], [['v' => 'up'], INF], [['v' => 'down'], -INF], [['v' => 'big'], 1.0e25]])];

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee("spyglass_metered_ratio{v=\"nan\"} NaN\nspyglass_metered_ratio{v=\"up\"} +Inf\nspyglass_metered_ratio{v=\"down\"} -Inf\nspyglass_metered_ratio{v=\"big\"} 1.0E+25\n", escape: false);
    });
});

function metricsFailedJob(string $uuid): void
{
    DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'job' => 'App\Jobs\Import', 'attempts' => 1,
        'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'failed_at' => '2026-03-01 11:00:00',
    ]);
}

/**
 * A task due every minute whose last run, at 12:00, ended with `$status`.
 */
function metricsTask(string $label, string $status): void
{
    DB::table(ScheduleModule::TASKS)->insert([
        'key' => sha1($label), 'label' => $label, 'type' => 'command', 'command' => "php artisan {$label}",
        'schedules' => json_encode([['expression' => '* * * * *', 'timezone' => 'UTC']]),
        'first_seen_at' => '2026-01-01 00:00:00', 'last_seen_at' => '2026-03-01 12:00:00',
    ]);
    DB::table(ScheduleModule::RUNS)->insert(['id' => (string) Str::ulid(), 'task' => sha1($label), 'started_at' => '2026-03-01 12:00:00', 'status' => $status, 'exit_code' => $status === 'failed' ? 1 : 0, 'host' => 'web-1']);
}

describe('denials', function () {
    beforeEach(fn () => config()->set('app.debug', true));

    it('runs the middleware of each endpoint, not the dashboard one', function () {
        $app = $this->bootApplication(['spyglass.monitoring.health.middleware' => ['throttle:60,1'], 'spyglass.monitoring.metrics.middleware' => ['auth.basic']]);
        $routes = $app['router']->getRoutes();

        expect($routes->getByName('spyglass.monitoring.health')->gatherMiddleware())->toBe(['throttle:60,1'])
            ->and($routes->getByName('spyglass.monitoring.metrics')->gatherMiddleware())->toBe(['auth.basic']);
    });

    it('is open without a token', function (?string $token) {
        $this->artisan('spyglass:monitor')->assertSuccessful();
        config()->set(['spyglass.monitoring.health.token' => $token, 'spyglass.monitoring.metrics.token' => $token]);

        $this->get('/spyglass/monitoring/health')->assertOk();
        $this->get('/spyglass/monitoring/metrics')->assertOk();
    })->with(['null' => null, 'empty' => '', 'blank' => '   ']);

    it('answers a plain 404 while disabled or with a token that is not a string, even from cached routes', function (array $config) {
        foreach (['health', 'metrics'] as $endpoint) {
            config()->set(array_combine(array_map(fn (string $key) => "spyglass.monitoring.{$endpoint}.{$key}", array_keys($config)), $config));

            $this->getJson("/spyglass/monitoring/{$endpoint}", ['Authorization' => 'Bearer x'])
                ->assertNotFound()->assertContent('Not Found')->assertHeader('Content-Type', 'text/plain; charset=utf-8');
        }
    })->with([
        'disabled' => [['enabled' => false]],
        'integer token' => [['token' => 123]],
        'array token' => [['token' => ['x']]],
    ]);

    it('does not register an endpoint that is disabled or whose token is not a string', function (array $config) {
        $app = $this->bootApplication($config);

        expect(routeMatches($app, '/spyglass/monitoring/health'))->toBeFalse()
            ->and(routeMatches($app, '/spyglass/monitoring/metrics'))->toBeFalse();
    })->with([
        'by default' => [['spyglass.monitoring.health.enabled' => null, 'spyglass.monitoring.metrics.enabled' => null]],
        'integer token' => [['spyglass.monitoring.health.token' => 123, 'spyglass.monitoring.metrics.token' => 123]],
    ]);

    it('keeps both endpoints off for a published config with the keys of 0.4 and no monitoring entry', function () {
        $published = Arr::except(require __DIR__.'/../config/spyglass.php', 'monitoring');
        $app = $this->bootApplication(['spyglass' => [
            ...$published,
            'metrics' => ['enabled' => true, 'token' => 'metrics-secret'],
            'health' => ['enabled' => true, 'token' => 'health-secret'],
        ]]);

        expect(routeMatches($app, '/spyglass/monitoring/health'))->toBeFalse()
            ->and(routeMatches($app, '/spyglass/monitoring/metrics'))->toBeFalse();
    });

    it('answers a plain 401 with the bearer challenge', function () {
        foreach (['health', 'metrics'] as $endpoint) {
            $this->getJson("/spyglass/monitoring/{$endpoint}", ['Authorization' => 'Bearer wrong'])
                ->assertUnauthorized()->assertContent('Unauthorized')->assertHeader('WWW-Authenticate', 'Bearer');
        }
    });
});
