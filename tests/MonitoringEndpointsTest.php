<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Sources;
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
    it('is not registered without its token, not even as a dashboard page', function () {
        $app = $this->bootApplication(['spyglass.health.token' => null, 'spyglass.metrics.token' => null]);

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

    it('answers 404 once its token is removed, even from cached routes', function () {
        config()->set('spyglass.health.token', '');

        $this->getJson('/spyglass/monitoring/health?token=')->assertNotFound();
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

        config()->set('spyglass.health.scheduler_late_after', 600);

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
        DB::connection(app(Spyglass::class)->connectionName())->getSchemaBuilder()->drop(Sources::GROUPS);

        $response = $this->getJson('/spyglass/monitoring/health?token=health-secret');

        $response->assertStatus(503)->assertJsonPath('failing.0', ['key' => 'scheduler', 'status' => 'unavailable']);
        expect($this->spyglassErrors)->toHaveCount(1);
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

    it('rejects proxied requests while internal only, whatever the trusted proxies', function (string $header) {
        TrustProxies::at('*');

        try {
            $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret', $header => '10.0.0.1'])->assertForbidden();

            config()->set('spyglass.metrics.internal_only', false);

            $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret', $header => '10.0.0.1'])->assertOk();
        } finally {
            TrustProxies::flushState();
        }
    })->with(['X-Forwarded-For', 'Forwarded', 'X-Real-IP']);

    it('exposes the heartbeats, unresolved exception groups, failed jobs, failing tasks and health checks', function () {
        Date::setTestNow('2026-03-01 12:00:00');
        config()->set('app.debug', false);
        Queue::connection('database')->push(new QueueJob);
        DB::table(QueueModule::AGGREGATES)->insert(['bucket' => '2026-03-01 12:00:00', 'connection' => 'sync', 'queue' => 'default', 'job' => 'A', 'queued' => 1]);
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
            ->toContain("# TYPE spyglass_schedule_failing_tasks gauge\nspyglass_schedule_failing_tasks 1\n")
            ->toContain("spyglass_health_check_status{check=\"debug\",status=\"ok\"} 1\nspyglass_health_check_status{check=\"debug\",status=\"warning\"} 0\nspyglass_health_check_status{check=\"debug\",status=\"error\"} 0\n")
            ->not->toContain('check="environment"')
            ->toEndWith("\n");
    });

    it('leaves out a metric it cannot read, and the metrics of a disabled module', function () {
        // The heartbeat and the exception groups share it.
        DB::connection(app(Spyglass::class)->connectionName())->getSchemaBuilder()->drop(Sources::GROUPS);
        config()->set(moduleKey('schedule').'.enabled', false);

        $body = $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])->assertOk()->getContent();

        expect($body)->not->toContain('spyglass_scheduler_heartbeat_age_seconds')
            ->not->toContain('spyglass_exception_groups_unresolved')
            ->not->toContain('spyglass_schedule_failing_tasks')
            ->toContain('spyglass_queue_failed_jobs 0')
            ->toContain('spyglass_health_check_status{');
        expect($this->spyglassErrors)->not->toBeEmpty();
        $this->spyglassErrors = [];
    });

    it('escapes label values', function () {
        DB::table(QueueModule::AGGREGATES)->insert(['bucket' => now()->toDateTimeString(), 'connection' => 'database', 'queue' => "we\"ird\\q\nx", 'job' => 'A', 'queued' => 1]);

        $this->get('/spyglass/monitoring/metrics', ['Authorization' => 'Bearer metrics-secret'])
            ->assertSee('spyglass_queue_oldest_pending_job_age_seconds{connection="database",queue="we\"ird\\\\q\nx"} 0', escape: false);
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
