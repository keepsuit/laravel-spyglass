<?php

use Composer\InstalledVersions;
use Illuminate\Cache\ArrayStore;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\AlertNotification;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Alerts\Monitor;
use Keepsuit\Spyglass\Alerts\NotificationKind;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Modules\Health\Advisories;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Tests\Fixtures\AlertingModule;
use Keepsuit\Spyglass\Tests\Fixtures\CheckedModule;
use Keepsuit\Spyglass\Tests\Fixtures\QueueJob;
use Keepsuit\Spyglass\Tests\Fixtures\WithAllModules;

uses(WithAllModules::class);

beforeEach(function () {
    $this->enableModule($this->app, QueueModule::class);
    $this->enableModule($this->app, HealthModule::class);
    // Health checks are tested on their own: here only the ones a test breaks.
    config()->set(moduleKey('health').'.alerts.error', false);
    Date::setTestNow('2026-03-01 12:00:00');
    Notification::fake();
    config()->set('app.name', 'Shop');
    config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
});

/**
 * Subjects of the alerts sent on `$channel`, in order.
 *
 * @return list<string>
 */
function sentAlerts(string $channel = 'mail'): array
{
    $subjects = [];

    foreach (Notification::sentNotifications()[AnonymousNotifiable::class] ?? [] as $notifications) {
        foreach ($notifications[AlertNotification::class] ?? [] as $sent) {
            if (in_array($channel, $sent['channels'], true)) {
                $subjects[] = $sent['notification']->subject();
            }
        }
    }

    return $subjects;
}

/**
 * @return list<AlertNotification>
 */
function sentNotifications(): array
{
    return array_merge(...array_map(
        fn (array $notifications) => array_column($notifications[AlertNotification::class] ?? [], 'notification'),
        array_values(Notification::sentNotifications()[AnonymousNotifiable::class] ?? []),
    ));
}

function failAlertDeletes(): void
{
    app(Spyglass::class)->connection()->beforeExecuting(function (string $query) {
        if (str_starts_with($query, 'delete') && str_contains($query, 'spyglass_alerts')) {
            throw new RuntimeException('Lock timeout');
        }
    });
}

function monitor(): void
{
    test()->artisan('spyglass:monitor')->assertSuccessful();
}

/**
 * An exception group first seen a minute ago.
 *
 * @param  array<string, mixed>  $group
 */
function newExceptionGroup(string $fingerprint, array $group = [], array $scopes = []): void
{
    seedExceptionGroup($fingerprint, ['first_seen_at' => '2026-03-01 11:59:00', 'last_seen_at' => '2026-03-01 11:59:00', ...$group], $scopes);
}

function updateExceptionGroup(string $fingerprint, array $values): void
{
    DB::table('spyglass_groups')->where('kind', 'exceptions')->where('fingerprint', $fingerprint)->update($values);
}

/**
 * The `chat` and `pager` channels in place of the fake: each records the subjects it sends, throws while listed in
 * `broken`, and moves the clock by `travel` seconds per send.
 */
function recordingChannels(): ArrayObject
{
    $state = new ArrayObject(['broken' => [], 'travel' => 0, 'chat' => [], 'pager' => []]);
    Notification::swap($manager = new ChannelManager(app()));

    foreach (['chat', 'pager'] as $name) {
        $manager->extend($name, fn () => new class($state, $name)
        {
            public function __construct(public ArrayObject $state, public string $name) {}

            public function send(object $notifiable, AlertNotification $notification): void
            {
                throw_if(in_array($this->name, $this->state['broken'], true), new RuntimeException("{$this->name} down"));
                $this->state[$this->name] = [...$this->state[$this->name], $notification->subject()];
                Date::setTestNow(Date::now()->addSeconds($this->state['travel']));
            }
        });
    }

    config()->set('spyglass.alerts.channels', ['pager' => 'ops', 'chat' => 'ops']);

    return $state;
}

/**
 * Replace the queue heartbeats with the one queue `database:default`, stuck as `$stuck['value']` says, or a throw for
 * `'throw'`.
 */
function fakeQueueHeartbeat(ArrayObject $stuck): void
{
    $queries = Mockery::mock(QueueQueries::class, [app(Spyglass::class)])->makePartial();
    $queries->shouldReceive('heartbeats')->andReturnUsing(function () use ($stuck) {
        throw_if($stuck['value'] === 'throw', new RuntimeException('Redis down'));

        return $stuck['value'] === 'gone' ? [] : [['connection' => 'database', 'queue' => 'default', 'pending' => 1, 'oldest_pending_seconds' => $stuck['value'] ? 120 : null, 'stuck_after_seconds' => 60, 'stuck' => $stuck['value']]];
    });
    app()->instance(QueueQueries::class, $queries);
}

function alertTask(string $label, string $type = 'command', ?string $description = null): void
{
    DB::table(ScheduleModule::TASKS)->insert([
        'key' => sha1($label), 'label' => $label, 'type' => $type, 'command' => $type === 'exec' ? $label : "php artisan {$label}", 'description' => $description,
        'schedules' => json_encode([['expression' => '0 3 * * *', 'timezone' => 'UTC']]),
        'first_seen_at' => '2026-01-01 00:00:00', 'last_seen_at' => '2026-03-01 12:00:00',
    ]);
}

function alertRun(string $label, string $status, string $at): void
{
    DB::table(ScheduleModule::RUNS)->insert(['id' => (string) Str::ulid(), 'task' => sha1($label), 'started_at' => $at, 'status' => $status, 'exit_code' => ['failed' => 1, 'success' => 0][$status] ?? null, 'host' => 'web-1']);
}

function alertFailedJob(string $uuid, string $job, ?string $at = null): void
{
    DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'job' => $job, 'attempts' => 1,
        'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'failed_at' => $at ?? Date::now('UTC')->toDateTimeString(),
    ]);
}

it('still sends the alerts and fails when the scheduler heartbeat cannot be recorded', function () {
    app()->instance(Heartbeats::class, new class(app(Spyglass::class)) extends Heartbeats
    {
        public function recordScheduler(): void
        {
            throw new RuntimeException('Database down');
        }
    });
    newExceptionGroup(str_repeat('a', 40));

    test()->artisan('spyglass:monitor')->assertFailed();

    expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException'])
        ->and(array_column($this->spyglassErrors, 'message'))->toBe(['Spyglass could not record the scheduler heartbeat: Database down']);

    $this->spyglassErrors = [];
});

describe('exceptions', function () {
    it('alerts once for a new exception group and again when it is reopened after being resolved', function () {
        newExceptionGroup(str_repeat('a', 40));

        monitor();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);

        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 12:00:00']);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException']);

        updateExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 12:00:01']);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException', '[Shop] Reopened exception: RuntimeException']);
    });

    it('alerts only for exception groups seen within the last hour, so the first run does not alert every past failure', function () {
        seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 10:59:59']);

        monitor();

        expect(sentAlerts())->toBe([]);
    });

    it('does not alert for an old unresolved group that occurs again', function () {
        seedExceptionGroup(str_repeat('a', 40), ['first_seen_at' => '2026-02-01 10:00:00', 'last_seen_at' => '2026-03-01 11:59:00']);

        monitor();

        expect(sentAlerts())->toBe([]);
    });

    it('labels an old group resolved then occurring again as reopened', function () {
        seedExceptionGroup(str_repeat('a', 40), ['first_seen_at' => '2026-02-01 10:00:00', 'resolved_at' => '2026-02-02 10:00:00', 'last_seen_at' => '2026-03-01 11:59:00']);

        monitor();

        expect(sentAlerts())->toBe(['[Shop] Reopened exception: RuntimeException']);
    });

    it('does not alert for a group reopened before the window', function () {
        seedExceptionGroup(str_repeat('a', 40), ['first_seen_at' => '2026-02-01 10:00:00', 'resolved_at' => '2026-02-02 10:00:00', 'last_seen_at' => '2026-03-01 11:59:00']);
        DB::table('spyglass_entries')->insert(['kind' => 'exceptions', 'fingerprint' => str_repeat('a', 40), 'recorded_at' => '2026-02-03 10:00:00', 'message' => 'Boom']);

        monitor();

        expect(sentAlerts())->toBe([]);
    });

    it('does not alert again when a resolution is undone by hand', function () {
        seedExceptionGroup(str_repeat('a', 40), ['first_seen_at' => '2026-02-01 10:00:00', 'resolved_at' => '2026-02-02 10:00:00', 'last_seen_at' => '2026-03-01 11:59:00']);
        monitor();

        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => null]);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Reopened exception: RuntimeException']);
    });

    it('alerts again for a group resolved and reopened between two runs', function () {
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 12:00:00', 'last_seen_at' => '2026-03-01 12:00:01']);
        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Reopened exception: RuntimeException']);
    });

    it('alerts for a new exception group even behind 100 already alerted', function () {
        foreach (range(1, 100) as $i) {
            newExceptionGroup(sha1((string) $i));
        }

        monitor();
        newExceptionGroup(str_repeat('a', 40), ['tag' => LogicException::class, 'last_seen_at' => '2026-03-01 11:58:00']);
        monitor();

        expect(sentAlerts())->toHaveCount(101)->toContain('[Shop] New exception: LogicException');
    });
});

describe('schedule', function () {
    it('alerts for a failing scheduled task and when it recovers', function () {
        alertTask('backup:run');

        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        monitor();
        monitor();
        alertRun('backup:run', 'success', '2026-03-01 11:59:00');
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: backup:run', '[Shop] Scheduled task recovered: backup:run']);
    });

    it('waits for the outcome of a run still running before recovering', function () {
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        monitor();

        alertRun('backup:run', 'running', '2026-03-01 11:59:00');
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: backup:run']);
    });

    it('names a task without its command line', function (string $label, string $type, ?string $description, string $name) {
        alertTask($label, $type, $description);
        alertRun($label, 'failed', '2026-03-01 03:00:00');

        monitor();

        expect(sentAlerts())->toBe(["[Shop] Scheduled task failed: {$name}"])
            ->and(json_encode(sentNotifications()[0]->toArray(new AnonymousNotifiable)))->not->toContain('demo');
    })->with([
        'artisan, arguments after a space' => ['backup:run --token=demo', 'command', null, 'backup:run'],
        'artisan, arguments after a tab' => ["backup:run\t--token=demo", 'command', null, 'backup:run'],
        'artisan, redirection without a space' => ['backup:run>/tmp/out', 'command', null, 'backup:run'],
        'artisan, pipe without a space' => ['backup:run|tee out', 'command', null, 'backup:run'],
        'artisan, nothing recognisable' => ['>/tmp/out', 'command', null, 'artisan command'],
        'exec with an environment prefix' => ['TOKEN=demo billing-sync', 'exec', null, 'shell command'],
        'with a description' => ['backup:run --token=demo', 'command', 'Nightly backup', 'Nightly backup'],
    ]);

    it('waits for the outcome of a run still running before recovering a removed task', function () {
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        monitor();

        alertRun('backup:run', 'running', '2026-03-01 11:59:00');
        DB::table(ScheduleModule::TASKS)->where('key', sha1('backup:run'))->update(['last_seen_at' => '2026-03-01 11:50:00']);
        // Newer: `backup:run` is no longer in the schedule.
        alertTask('other:run');
        monitor();

        expect(sentAlerts())->toContain('[Shop] Scheduled task failed: backup:run')
            ->not->toContain('[Shop] Scheduled task recovered: backup:run');
    });
});

describe('queues', function () {
    beforeEach(function () {
        config()->set(moduleKey('queue').'.stuck_after', ['*' => 60]);
        Queue::connection('database')->push(new QueueJob);
        $this->travel(2)->minutes();
    });

    it('alerts for a queue stuck on two runs in a row, and when it is no longer stuck', function () {
        monitor();

        expect(sentAlerts())->toBe([]);

        $this->travel(1)->minutes();
        monitor();
        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);

        DB::table('jobs')->delete();
        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default', '[Shop] Queue no longer stuck: database / default']);
    });

    it('does not alert for a queue stuck once', function () {
        monitor();
        DB::table('jobs')->delete();
        $this->travel(1)->minutes();
        monitor();
        Queue::connection('database')->push(new QueueJob);
        $this->travel(2)->minutes();
        monitor();

        expect(sentAlerts())->toBe([]);
    });

    it('neither alerts nor recovers while the age is unavailable', function () {
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));

        monitor();
        $stuck['value'] = null;
        monitor();
        $stuck['value'] = true;
        monitor();

        expect(sentAlerts())->toBe([]);

        monitor();
        $stuck['value'] = null;
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);
    });

    it('alerts for a stuck queue while the cache is down', function () {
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

            public function lock($name, $seconds = 0, $owner = null)
            {
                throw new RuntimeException('Cache down');
            }
        }));
        Cache::forgetDriver('array');

        monitor();
        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);
        $this->spyglassErrors = [];
    });

    it('does not confirm a stuck queue across a failed state read', function () {
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));
        $failing = new ArrayObject(['rows' => false]);
        $this->app->instance(Monitor::class, new class(app(Spyglass::class), $failing) extends Monitor
        {
            public function __construct(Spyglass $spyglass, public ArrayObject $failing)
            {
                parent::__construct($spyglass);
            }

            protected function rows(string $condition): Collection
            {
                throw_if($this->failing['rows'] && $condition === 'queue.stuck', new RuntimeException('State down'));

                return parent::rows($condition);
            }
        });

        monitor();
        $failing['rows'] = true;
        monitor();
        $failing['rows'] = false;
        monitor();

        expect(sentAlerts())->toBe([]);
        $this->spyglassErrors = [];
    });

    it('does not confirm a stuck queue on a run long after the first', function () {
        fakeQueueHeartbeat(new ArrayObject(['value' => true]));

        monitor();
        $this->travel(3)->minutes();
        monitor();

        expect(sentAlerts())->toBe([]);

        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);
    });

    it('does not confirm a stuck queue across a failed read', function () {
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));

        monitor();
        $stuck['value'] = 'throw';
        monitor();
        $stuck['value'] = true;
        monitor();

        expect(sentAlerts())->toBe([])
            ->and($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });
});

it('alerts for a health check in error and when it recovers', function () {
    config()->set(moduleKey('health').'.alerts.error', true);
    config()->set(moduleKey('health').'.connections', []);
    config()->set(moduleKey('health').'.cache_stores', []);
    config()->set('app.debug', true);
    app()['env'] = 'production';

    try {
        monitor();
        config()->set('app.debug', false);
        monitor();
    } finally {
        // Rolling back migrations asks for confirmation in production.
        app()['env'] = 'testing';
    }

    expect(sentAlerts())->toBe(['[Shop] Health check in error: Debug mode', '[Shop] Health check recovered: Debug mode']);
});

it('alerts once for each new security advisory and when it no longer applies, never as a check in error', function () {
    config()->set(moduleKey('health').'.advisories.enabled', true);
    config()->set(moduleKey('health').'.alerts.error', true);
    $advisory = fn (string $id) => ['advisoryId' => $id, 'title' => "Flaw {$id}", 'affectedVersions' => '>=0.0.1', 'severity' => 'high', 'cve' => null];
    $advisories = [];
    Http::fake([Advisories::URL => function () use (&$advisories) {
        return Http::response(['advisories' => ['composer/semver' => $advisories]]);
    }]);
    $refresh = function (array ...$list) use (&$advisories) {
        $advisories = $list;
        test()->artisan('spyglass:advisories')->assertSuccessful();
    };

    $refresh($advisory('PKSA-aaaa'), $advisory('PKSA-bbbb'));
    monitor();
    monitor();
    $refresh($advisory('PKSA-aaaa'));
    monitor();

    expect(sentAlerts())->toBe([
        '[Shop] Security advisory for composer/semver: Flaw PKSA-aaaa',
        '[Shop] Security advisory for composer/semver: Flaw PKSA-bbbb',
        '[Shop] Advisory no longer applies to composer/semver: Flaw PKSA-bbbb',
    ])
        ->and(sentNotifications()[0]->lines())->toBe(['Installed version: '.InstalledVersions::getPrettyVersion('composer/semver'), 'Affected versions: >=0.0.1', 'Severity: high'])
        ->and(sentNotifications()[0]->url())->toEndWith('/spyglass/health');
});

it('does not evaluate the advisories while the option is off', function () {
    config()->set(moduleKey('health').'.advisories.enabled', true);
    Http::fake([Advisories::URL => Http::response(['advisories' => ['composer/semver' => [['advisoryId' => 'PKSA-aaaa', 'title' => 'Flaw', 'affectedVersions' => '>=0.0.1']]]])]);
    $this->artisan('spyglass:advisories')->assertSuccessful();
    config()->set(moduleKey('health').'.advisories.enabled', false);

    monitor();

    expect(sentAlerts())->toBe([]);
});

it('alerts for a custom module health check in error and when it recovers', function () {
    config()->set(moduleKey('health').'.alerts.error', true);
    config()->set(moduleKey('health').'.connections', []);
    config()->set(moduleKey('health').'.cache_stores', []);
    config()->set('spyglass.modules.'.CheckedModule::class, ['enabled' => true]);
    CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => Result::error(message: "Gateway down\n#0 /app/Secret.php"))];

    monitor();
    CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => Result::ok())];
    monitor();

    expect(sentAlerts())->toBe(['[Shop] Health check in error: Payments', '[Shop] Health check recovered: Payments'])
        ->and(sentNotifications()[0]->lines())->toBe(['Gateway down']);
});

it('keeps the first line of a message whatever its line breaks and encoding', function (string $message, ?string $line) {
    if (! mb_check_encoding($message, 'UTF-8') && DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Only SQLite stores invalid UTF-8.');
    }

    newExceptionGroup(str_repeat('a', 40), ['message' => $message]);

    monitor();

    expect(sentNotifications()[0]->lines()[0])->toBe($line ?? 'Location: app/Foo.php:1');
})->with([
    'unicode letters' => ["Åland failed\nStack trace:\n#0 /app/Secret.php", 'Åland failed'],
    'unicode line separator' => ["Boom\u{2028}#0 /app/Secret.php", 'Boom'],
    'blank first line' => ["\n#0 /app/Secret.php", null],
    'invalid UTF-8' => ["Boom \xFF\n#0 /app/Secret.php", 'Boom ?'],
]);

it('sends only the first line of a message, never a stack trace in it', function () {
    newExceptionGroup(str_repeat('a', 40), ['message' => "Boom\nStack trace:\n#0 /app/Secret.php(12): run()"]);

    monitor();

    expect(sentNotifications()[0]->lines()[0])->toBe('Boom')
        ->and(json_encode(sentNotifications()[0]->toArray(new AnonymousNotifiable)))->not->toContain('Secret');
});

describe('failed jobs', function () {
    beforeEach(fn () => config()->set(moduleKey('queue').'.alerts.failed_jobs', true));

    it('alerts per job class with failed jobs in the last hour, once enabled', function () {
        config()->set(moduleKey('queue').'.alerts.failed_jobs', false);
        alertFailedJob('1', 'App\Jobs\SendInvoice');

        monitor();

        expect(sentAlerts())->toBe([]);

        config()->set(moduleKey('queue').'.alerts.failed_jobs', true);
        monitor();
        alertFailedJob('2', 'App\Jobs\SendInvoice');
        alertFailedJob('3', 'App\Jobs\SyncStock');
        monitor();
        $this->travel(61)->minutes();
        monitor();

        expect(sentAlerts())->toBe([
            '[Shop] Failed jobs: App\Jobs\SendInvoice',
            '[Shop] Failed jobs: App\Jobs\SyncStock',
            '[Shop] No failed jobs for 60 minutes: App\Jobs\SendInvoice',
            '[Shop] No failed jobs for 60 minutes: App\Jobs\SyncStock',
        ]);
    });

    it('links the report of the latest failed job of the class', function () {
        alertFailedJob('old', 'App\Jobs\SendInvoice', '2026-03-01 11:30:00');
        alertFailedJob('latest', 'App\Jobs\SendInvoice', '2026-03-01 11:59:00');

        monitor();

        expect(sentNotifications()[0]->promptUrl())->toBe('http://localhost/spyglass/api/queue/failed-jobs/latest?format=agent-markdown');
    });

    it('keeps the latest classes when more than 100 failed in the last hour', function () {
        foreach (range(1, 100) as $i) {
            alertFailedJob("a{$i}", "App\\Jobs\\Busy{$i}", '2026-03-01 11:30:00');
            alertFailedJob("b{$i}", "App\\Jobs\\Busy{$i}", '2026-03-01 11:30:00');
        }
        alertFailedJob('new', 'App\Jobs\SendInvoice');

        monitor();

        expect(sentAlerts())->toContain('[Shop] Failed jobs: App\Jobs\SendInvoice');
    });
});

it('sends only the conditions on by default when a module has no alerts option', function () {
    foreach (['exceptions', 'queue', 'logs'] as $module) {
        config()->set(moduleKey($module), array_diff_key(config(moduleKey($module)), ['alerts' => true]));
    }

    newExceptionGroup(str_repeat('a', 40));
    alertFailedJob('1', 'App\Jobs\SendInvoice');
    DB::table('spyglass_entries')->insert(['kind' => 'logs', 'fingerprint' => sha1('x'), 'tag' => 'critical', 'message' => 'Payment gateway down', 'recorded_at' => Date::now('UTC')->format('Y-m-d H:i:s.v')]);

    monitor();

    expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);
});

it('alerts for log messages at critical and above, once enabled', function () {
    config()->set(moduleKey('logs').'.alerts.critical', true);
    $log = fn (string $level, string $message) => DB::table('spyglass_entries')->insert([
        'kind' => 'logs', 'fingerprint' => sha1($level.$message), 'tag' => $level, 'message' => $message, 'recorded_at' => Date::now('UTC')->format('Y-m-d H:i:s.v'),
    ]);
    $log('error', 'Payment declined');
    $log('critical', "Payment gateway down\nStack trace:\n#0 /app/Secret.php");

    monitor();
    $this->travel(61)->minutes();
    monitor();

    expect(sentAlerts())->toBe(['[Shop] Critical log: Payment gateway down', '[Shop] Critical log quiet for 60 minutes: Payment gateway down']);
});

describe('reminders', function () {
    beforeEach(fn () => config()->set('spyglass.alerts.remind_after', 2));

    it('reminds every remind_after hours while an exception still occurs', function () {
        newExceptionGroup(str_repeat('a', 40));

        monitor();
        $this->travel(119)->minutes();
        updateExceptionGroup(str_repeat('a', 40), ['last_seen_at' => Date::now('UTC')->format('Y-m-d H:i:s')]);
        monitor();
        $this->travel(1)->minutes();
        monitor();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Still failing: New exception: RuntimeException']);
    });

    it('records a notification at its send, not at the start of the run', function () {
        $channels = recordingChannels();
        config()->set('spyglass.alerts.channels', ['chat' => 'ops']);
        $channels['travel'] = 120;
        newExceptionGroup(str_repeat('a', 40));

        monitor();
        updateExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 12:01:00']);
        $this->travel(2)->hours();
        monitor();

        expect($channels['chat'])->toBe(['[Shop] New exception: RuntimeException']);
    });

    it('does not remind of an exception that no longer occurs', function () {
        newExceptionGroup(str_repeat('a', 40));

        monitor();
        $this->travel(3)->hours();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);
    });

    it('reminds of a failing task', function () {
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');

        monitor();
        $this->travel(2)->hours();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: backup:run', '[Shop] Still failing: Scheduled task failed: backup:run']);
    });

    it('sends no reminder with remind_after at 0', function () {
        config()->set('spyglass.alerts.remind_after', 0);
        newExceptionGroup(str_repeat('a', 40));

        monitor();
        $this->travel(1)->minutes();
        updateExceptionGroup(str_repeat('a', 40), ['last_seen_at' => Date::now('UTC')->format('Y-m-d H:i:s')]);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);
    });
});

describe('channels', function () {
    it('sends on every channel even when one throws, and retries only that one', function () {
        $channels = recordingChannels();
        $channels['broken'] = ['pager'];
        newExceptionGroup(str_repeat('a', 40));

        monitor();

        expect($channels['chat'])->toBe(['[Shop] New exception: RuntimeException'])
            ->and($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('[pager]');
        $this->spyglassErrors = [];

        $channels['broken'] = [];
        $this->travel(1)->minutes();
        monitor();

        expect($channels['chat'])->toBe(['[Shop] New exception: RuntimeException'])
            ->and($channels['pager'])->toBe(['[Shop] New exception: RuntimeException']);
    });

    it('retries a recovery that could not be sent, and resolves silently a failure nobody was told of', function () {
        $channels = recordingChannels();
        config()->set('spyglass.alerts.channels', ['pager' => 'ops']);
        newExceptionGroup(str_repeat('a', 40));

        monitor();
        $channels['broken'] = ['pager'];
        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 12:00:00']);
        monitor();
        $channels['broken'] = [];
        monitor();

        expect($channels['pager'])->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException']);

        $channels['broken'] = ['pager'];
        newExceptionGroup(str_repeat('b', 40));
        monitor();
        updateExceptionGroup(str_repeat('b', 40), ['resolved_at' => '2026-03-01 12:00:00']);
        $channels['broken'] = [];
        monitor();

        expect($channels['pager'])->toHaveCount(2)
            ->and(DB::table('spyglass_alerts')->count())->toBe(0);
        $this->spyglassErrors = [];
    });

    it('tells every channel of a relapse, even one still owed the recovery', function () {
        $channels = recordingChannels();
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        $channels['broken'] = ['pager'];
        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 12:00:00']);
        monitor();
        $channels['broken'] = [];
        updateExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 12:00:01']);
        monitor();

        expect($channels['chat'])->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException', '[Shop] Reopened exception: RuntimeException'])
            ->and($channels['pager'])->toBe(['[Shop] New exception: RuntimeException', '[Shop] Reopened exception: RuntimeException']);
        $this->spyglassErrors = [];
    });

    it('confirms a relapsing queue on two runs again', function () {
        $channels = recordingChannels();
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));
        monitor();
        monitor();

        $channels['broken'] = ['pager'];
        $stuck['value'] = false;
        monitor();
        $channels['broken'] = [];
        $stuck['value'] = true;
        monitor();

        expect($channels['chat'])->toBe(['[Shop] Queue stuck: database / default', '[Shop] Queue no longer stuck: database / default']);

        monitor();

        expect($channels['chat'])->toHaveCount(3)
            ->and($channels['pager'])->toBe(['[Shop] Queue stuck: database / default', '[Shop] Queue stuck: database / default']);
        $this->spyglassErrors = [];
    });

    it('stops sending before the lock expires and sends the rest on the next run', function () {
        $channels = recordingChannels();
        config()->set('spyglass.alerts.channels', ['chat' => 'ops']);
        $channels['travel'] = 300;
        newExceptionGroup(str_repeat('a', 40));
        newExceptionGroup(str_repeat('b', 40), ['tag' => LogicException::class]);

        monitor();

        expect($channels['chat'])->toHaveCount(1);

        monitor();

        expect($channels['chat'])->toHaveCount(2);
    });

    it('holds the lock for longer than a send started at the cutoff can last', function () {
        $ttls = new ArrayObject;
        Cache::extend('array', fn () => Cache::repository(new class($ttls) extends ArrayStore
        {
            public function __construct(public ArrayObject $ttls)
            {
                parent::__construct();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                $this->ttls[] = $seconds;

                return parent::lock($name, $seconds, $owner);
            }
        }));
        Cache::forgetDriver('array');

        monitor();

        expect($ttls->getArrayCopy())->toBe([600]);
    });

    it('parses a comma-separated list of mail addresses', function () {
        $_ENV['SPYGLASS_ALERTS_MAIL'] = 'ops@example.com, dev@example.com';

        try {
            $config = require __DIR__.'/../config/spyglass.php';
        } finally {
            unset($_ENV['SPYGLASS_ALERTS_MAIL']);
        }

        expect($config['alerts']['channels']['mail'])->toBe(['ops@example.com', 'dev@example.com']);
    });
});

describe('state', function () {
    it('forgets silently a key no longer reported for a day, so its return is a new failure', function () {
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));
        monitor();
        monitor();

        $stuck['value'] = 'gone';
        $this->travel(23)->hours();
        monitor();

        expect(DB::table('spyglass_alerts')->count())->toBe(1);

        $this->travel(2)->hours();
        monitor();

        expect(DB::table('spyglass_alerts')->count())->toBe(0)
            ->and(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);

        $stuck['value'] = true;
        monitor();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default', '[Shop] Queue stuck: database / default']);
    });

    it('treats a key back on the first run after a day as a new failure', function () {
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));
        monitor();
        monitor();

        $stuck['value'] = 'gone';
        $this->travel(20)->hours();
        monitor();
        $this->travel(5)->hours();
        $stuck['value'] = true;
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default'])
            ->and(DB::table('spyglass_alerts')->value('status'))->toBe('pending');
    });

    it('sends the recoveries owed after a scheduler outage longer than the expiry', function () {
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        $this->travel(25)->hours();
        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => Date::now('UTC')->toDateTimeString()]);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException'])
            ->and(DB::table('spyglass_alerts')->count())->toBe(0);
    });

    it('restarts the expiry of the keys left out by the first run after an outage', function () {
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));
        monitor();
        monitor();

        $stuck['value'] = 'gone';
        $this->travel(25)->hours();
        monitor();
        $this->travel(23)->hours();
        monitor();

        expect(DB::table('spyglass_alerts')->count())->toBe(1);

        $this->travel(2)->hours();
        monitor();

        expect(DB::table('spyglass_alerts')->count())->toBe(0);
    });

    it('restarts the expiry when the last evaluation is unknown', function () {
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));
        monitor();
        monitor();

        $stuck['value'] = 'gone';
        $this->travel(2)->hours();
        DB::table('spyglass_groups')->where('kind', 'heartbeat')->where('fingerprint', sha1('alerts'))->delete();
        monitor();
        $this->travel(23)->hours();
        monitor();

        expect(DB::table('spyglass_alerts')->count())->toBe(1);
    });

    it('does not confirm a stuck queue across an outage', function () {
        fakeQueueHeartbeat(new ArrayObject(['value' => true]));
        monitor();

        $this->travel(25)->hours();
        monitor();

        expect(sentAlerts())->toBe([]);

        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);
    });

    it('sends the recovery of a task still running on the first run after an outage', function () {
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        monitor();

        $this->travel(25)->hours();
        alertRun('backup:run', 'running', '2026-03-02 12:59:00');
        monitor();
        $this->travel(1)->minutes();
        alertRun('backup:run', 'success', '2026-03-02 13:00:00');
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: backup:run', '[Shop] Scheduled task recovered: backup:run']);
    });

    it('sends the owed recoveries when the channels come back after a day without them', function () {
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        config()->set('spyglass.alerts.channels', []);
        $this->travel(25)->hours();
        monitor();

        config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => Date::now('UTC')->toDateTimeString()]);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException']);
    });

    it('sends a recovery once and keeps alerting when its state cannot be deleted', function () {
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        failAlertDeletes();
        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 11:59:30']);
        newExceptionGroup(str_repeat('b', 40), ['tag' => LogicException::class]);
        monitor();
        monitor();

        expect(sentAlerts())->toBe([
            '[Shop] New exception: RuntimeException',
            '[Shop] Exception resolved: RuntimeException',
            '[Shop] New exception: LogicException',
        ]);
        $this->spyglassErrors = [];
    });

    it('keeps evaluating the conditions when the keys past their retention cannot be forgotten', function () {
        DB::table('spyglass_alerts')->insert(['condition' => 'logs.critical', 'key_hash' => sha1('x'), 'key' => 'x', 'status' => 'failing', 'alert' => '{}', 'notified' => '{}', 'evaluated_at' => '2026-02-01 00:00:00.000']);
        failAlertDeletes();
        newExceptionGroup(str_repeat('a', 40));

        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException'])
            ->and($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });

    it('forgets silently the alerts of a condition turned off', function () {
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        config()->set(moduleKey('exceptions').'.alerts.new', false);
        monitor();

        expect(DB::table('spyglass_alerts')->count())->toBe(0)
            ->and(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);
    });

    it('still alerts while the cache cannot lock', function () {
        Cache::extend('array', fn () => Cache::repository(new class extends ArrayStore
        {
            public function lock($name, $seconds = 0, $owner = null)
            {
                throw new RuntimeException('Cache down');
            }
        }));
        Cache::forgetDriver('array');
        newExceptionGroup(str_repeat('a', 40));

        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException'])
            ->and($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });
});

it('evaluates nothing without a channel route, and still records the heartbeat', function () {
    config()->set('spyglass.alerts.channels', ['mail' => null, 'slack' => '']);
    newExceptionGroup(str_repeat('a', 40));

    monitor();

    expect(Notification::sentNotifications())->toBe([])
        ->and(DB::table('spyglass_alerts')->count())->toBe(0)
        ->and(app(Heartbeats::class)->schedulerAge())->toBe(0);
});

it('skips a condition turned off', function () {
    config()->set(moduleKey('exceptions').'.alerts.new', false);
    newExceptionGroup(str_repeat('a', 40));

    monitor();

    expect(sentAlerts())->toBe([]);
});

it('keeps evaluating the other conditions when one fails', function () {
    $this->app->instance(ScheduleQueries::class, Mockery::mock(ScheduleQueries::class)->shouldReceive('tasks')->andThrow(new RuntimeException('Schedule down'))->getMock());
    newExceptionGroup(str_repeat('a', 40));

    monitor();

    expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException'])
        ->and($this->spyglassErrors)->toHaveCount(1)
        ->and($this->spyglassErrors[0]->message)->toContain('schedule');
    $this->spyglassErrors = [];
});

describe('content', function () {
    function exceptionAlert(NotificationKind $kind = NotificationKind::Failing): AlertNotification
    {
        return new AlertNotification([
            'subject' => 'New exception: RuntimeException',
            'resolved' => 'Exception resolved: RuntimeException',
            'lines' => ['Boom', 'Location: app/Foo.php:1'],
            'path' => 'exceptions/'.str_repeat('a', 40),
            'prompt' => 'exceptions/'.str_repeat('a', 40).'?format=agent-markdown',
        ], $kind);
    }

    it('links the mail to the dashboard page and its report for a coding agent', function () {
        $mail = exceptionAlert()->toMail(new AnonymousNotifiable);

        expect($mail->subject)->toBe('[Shop] New exception: RuntimeException')
            ->and($mail->level)->toBe('error')
            ->and($mail->introLines)->toBe(['Boom', 'Location: app/Foo.php:1', 'Report for a coding agent: http://localhost/spyglass/api/exceptions/'.str_repeat('a', 40).'?format=agent-markdown'])
            ->and($mail->actionUrl)->toBe('http://localhost/spyglass/exceptions/'.str_repeat('a', 40));
    });

    it('drops the details and the report from a recovery', function () {
        $mail = exceptionAlert(NotificationKind::Resolved)->toMail(new AnonymousNotifiable);

        expect($mail->subject)->toBe('[Shop] Exception resolved: RuntimeException')
            ->and($mail->level)->toBe('success')
            ->and($mail->introLines)->toBe([]);
    });

    it('builds a slack message with the details and the links', function () {
        $slack = exceptionAlert()->toSlack(new AnonymousNotifiable)->toArray();

        expect($slack['text'])->toBe('[Shop] New exception: RuntimeException')
            ->and($slack['blocks'][0]['text']['text'])->toBe("[Shop] New exception: RuntimeException\nBoom\nLocation: app/Foo.php:1")
            ->and(array_column($slack['blocks'][1]['elements'], 'url'))->toBe([
                'http://localhost/spyglass/exceptions/'.str_repeat('a', 40),
                'http://localhost/spyglass/api/exceptions/'.str_repeat('a', 40).'?format=agent-markdown',
            ]);
    });

    it('never puts a trace or a context in an alert', function () {
        newExceptionGroup(str_repeat('a', 40), scopes: ['tenant:acme']);
        DB::table('spyglass_entries')->update(['body' => json_encode(['trace' => [['file' => 'app/Secret.php']], 'cause' => null]), 'context' => json_encode(['token' => 'secret'])]);

        monitor();

        Notification::assertSentOnDemand(AlertNotification::class, function (AlertNotification $notification) {
            $sent = json_encode([$notification->toArray(new AnonymousNotifiable), $notification->toMail(new AnonymousNotifiable)->toArray()]);

            return str_contains($sent, 'Boom') && ! str_contains($sent, 'Secret') && ! str_contains($sent, 'secret');
        });
    });
});

describe('custom modules', function () {
    beforeEach(function () {
        AlertingModule::$results = [];
        AlertingModule::$confirm = false;
        AlertingModule::$conditions = null;
        AlertingModule::$failure = null;
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
    });

    it('alerts for a condition a custom module declares, and when it recovers', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api', ['Release: 42'], 'deploys/api')];
        monitor();
        AlertingModule::$results = ['api' => false];
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] Deploy recovered: api'])
            ->and(sentNotifications()[0]->lines())->toBe(['Release: 42'])
            ->and(sentNotifications()[0]->url())->toBe('http://localhost/spyglass/deploys/api');
    });

    it('skips a condition its module turns off, and forgets its alerts silently', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        config()->set('spyglass.modules.'.AlertingModule::class.'.alerts.down', false);
        monitor();
        config()->set('spyglass.modules.'.AlertingModule::class.'.alerts.down', true);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] Deploy failed: api']);
    });

    it('forgets silently the alerts of a condition no longer declared or of a disabled module', function (Closure $remove) {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        $remove();
        monitor();

        expect(DB::table('spyglass_alerts')->count())->toBe(0)
            ->and(sentAlerts())->toBe(['[Shop] Deploy failed: api']);
    })->with([
        'no longer declared' => [fn () => AlertingModule::$conditions = []],
        'module disabled' => [fn () => config()->set('spyglass.modules.'.AlertingModule::class.'.enabled', false)],
    ]);

    it('sends only the first line of each text of a custom alert, clipped', function () {
        AlertingModule::$results = ['api' => new Alert(
            "Deploy failed: api\n#0 /app/Secret.php(12): run()",
            "Deploy recovered: api\n#0 /app/Secret.php",
            ["Release 42\nStack trace:\n#0 /app/Secret.php", "\n#0 /app/Secret.php", str_repeat('x', 300)],
        )];
        monitor();
        AlertingModule::$results = ['api' => false];
        monitor();

        [$failing, $resolved] = sentNotifications();

        expect($failing->subject())->toBe('[Shop] Deploy failed: api')
            ->and($failing->lines())->toBe(['Release 42', str_repeat('x', 200).'…'])
            ->and($resolved->subject())->toBe('[Shop] Deploy recovered: api')
            ->and(json_encode([$failing->toArray(new AnonymousNotifiable), $resolved->toArray(new AnonymousNotifiable)]))->not->toContain('Secret');
    });

    it('alerts for a custom condition to confirm only when it fails on two runs in a row', function () {
        AlertingModule::$confirm = true;
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        expect(sentAlerts())->toBe([]);

        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api']);
    });

    it('keeps evaluating the other modules, and keeps the alerts of a module whose conditions cannot be read', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        AlertingModule::$failure = new RuntimeException('Broken module');
        newExceptionGroup(str_repeat('a', 40));
        monitor();
        AlertingModule::$failure = null;
        AlertingModule::$results = ['api' => false];
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] New exception: RuntimeException', '[Shop] Deploy recovered: api'])
            ->and($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });

    it('links a custom alert without a page to the dashboard', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        expect(sentNotifications()[0]->url())->toBe('http://localhost/spyglass');
    });

    it('rejects a condition name that cannot be a config key', function (string $name) {
        expect(fn () => new Condition($name, fn () => []))->toThrow(InvalidArgumentException::class);
    })->with(['dot' => 'deploy.failed', 'uppercase' => 'Down', 'too long' => str_repeat('a', 33)]);

    it('drops a path or a prompt that cannot be part of a URL', function (string $value, ?string $url) {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api', path: $value, prompt: $value)];
        monitor();

        expect(sentNotifications()[0]->url())->toBe($url ?? 'http://localhost/spyglass')
            ->and(sentNotifications()[0]->promptUrl())->toBe($url === null ? null : str_replace('/spyglass/', '/spyglass/api/', $url));
    })->with([
        'leading slash' => ['/deploys/api', 'http://localhost/spyglass/deploys/api'],
        'line break' => ["deploys/api\n#0 /app/Secret.php", null],
        'trailing line break' => ["deploys/api\n", null],
        'space' => ['deploys/api now', null],
        'too long' => [str_repeat('a', 2049), null],
        'only a slash' => ['/', null],
    ]);

    it('starts at most 100 alerts of a condition per run, and the rest on the next runs', function () {
        AlertingModule::$results = array_combine(
            array_map(fn (int $i) => "app-{$i}", range(1, 150)),
            array_map(fn (int $i) => new Alert("Deploy failed: app-{$i}", "Deploy recovered: app-{$i}"), range(1, 150)),
        );
        monitor();

        expect(sentAlerts())->toHaveCount(100);

        monitor();

        expect(sentAlerts())->toHaveCount(150)
            ->and(array_unique(sentAlerts()))->toHaveCount(150);
    });

    it('still prunes and stamps the evaluation of the other modules when one cannot declare its conditions', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();
        DB::table('spyglass_alerts')->insert(['condition' => 'gone.down', 'key_hash' => sha1('x'), 'key' => 'x', 'status' => 'failing', 'alert' => '{}', 'notified' => '{}', 'evaluated_at' => '2026-03-01 12:00:00.000']);

        $this->travel(5)->minutes();
        AlertingModule::$failure = new RuntimeException('Broken module');
        monitor();

        expect(DB::table('spyglass_alerts')->pluck('condition')->all())->toBe(['alerting.down'])
            ->and(app(Heartbeats::class)->alertsAge())->toBe(0)
            ->and($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });

    it('rejects a module declaring two conditions with the same name, and keeps evaluating the others', function () {
        AlertingModule::$conditions = [new Condition('down', fn () => ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')]), new Condition('down', fn () => [])];
        newExceptionGroup(str_repeat('a', 40));

        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException'])
            ->and($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('alerting');
        $this->spyglassErrors = [];
    });

    it('reminds of a custom alert only when it showed again, whatever the time zone of its last time', function () {
        config()->set('spyglass.alerts.remind_after', 1);
        $alert = fn (DateTimeInterface $at) => ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api', activeAt: $at)];
        AlertingModule::$results = $alert(Date::now('Europe/Rome')->toImmutable());
        monitor();

        $this->travel(2)->hours();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api']);

        AlertingModule::$results = $alert(Date::now('Europe/Rome')->subMinute());
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] Still failing: Deploy failed: api']);
    });

    it('turns off every alert of a module with its alerts option set to false', function () {
        config()->set(moduleKey('exceptions').'.alerts', false);
        config()->set('spyglass.modules.'.AlertingModule::class.'.alerts', false);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        newExceptionGroup(str_repeat('a', 40));

        monitor();

        expect(sentAlerts())->toBe([]);
    });

    it('names a custom alert by its condition and key when its subject is blank', function () {
        AlertingModule::$results = ['api' => new Alert("\n#0 /app/Secret.php", '  ')];
        monitor();
        AlertingModule::$results = ['api' => false];
        monitor();

        expect(sentAlerts())->toBe(['[Shop] alerting.down: api', '[Shop] alerting.down: api']);
    });

    it('sends at most 10 lines of a custom alert', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api', array_map(fn (int $i) => "Line {$i}", range(1, 15)))];
        monitor();

        expect(sentNotifications()[0]->lines())->toBe(array_map(fn (int $i) => "Line {$i}", range(1, 10)));
    });

    it('keeps the state of a key reported as null, as unknown', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();
        AlertingModule::$results = ['api' => null];
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api']);

        AlertingModule::$results = ['api' => false];
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] Deploy recovered: api']);
    });

    it('keeps the alerts of a custom condition that throws, and evaluates the others', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        AlertingModule::$results = fn () => throw new RuntimeException('Deploys down');
        newExceptionGroup(str_repeat('a', 40));
        monitor();
        AlertingModule::$results = ['api' => false];
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] New exception: RuntimeException', '[Shop] Deploy recovered: api'])
            ->and($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('alerting.down');
        $this->spyglassErrors = [];
    });

    it('does not confirm a custom condition across a run whose module could not declare its conditions', function () {
        AlertingModule::$confirm = true;
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        $this->travel(1)->minutes();
        AlertingModule::$failure = new RuntimeException('Broken module');
        monitor();

        $this->travel(1)->minutes();
        AlertingModule::$failure = null;
        monitor();

        expect(sentAlerts())->toBe([])
            ->and($this->spyglassErrors)->toHaveCount(1);
        $this->spyglassErrors = [];
    });
});
