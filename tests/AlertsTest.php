<?php

use Composer\InstalledVersions;
use Illuminate\Cache\ArrayStore;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Factory;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\AlertNotification;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Alerts\DigestNotification;
use Keepsuit\Spyglass\Alerts\Monitor;
use Keepsuit\Spyglass\Alerts\Mutes;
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
    AlertingModule::$results = [];
    AlertingModule::$grace = 0;
    AlertingModule::$conditions = null;
    AlertingModule::$failure = null;
});

/**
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
 * @param  list<array{title: string, note: ?string, path: ?string}>  $rows
 * @return list<string>
 */
function digestLines(array $rows): array
{
    return array_map(fn (array $row) => $row['title'].($row['note'] === null ? '' : " ({$row['note']})"), $rows);
}

function sentDigest(): ?DigestNotification
{
    foreach (Notification::sentNotifications()[AnonymousNotifiable::class] ?? [] as $notifications) {
        foreach ($notifications[DigestNotification::class] ?? [] as $sent) {
            return $sent['notification'];
        }
    }

    return null;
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

function monitorEveryMinute(int $runs): void
{
    foreach (range(1, $runs) as $run) {
        monitor();
        test()->travel(1)->minutes();
    }
}

function alertRow(string $condition): ?stdClass
{
    return DB::table('spyglass_alerts')->where('condition', $condition)->first();
}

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

function alertTask(string $label, string $type = 'command', ?string $description = null, string $expression = '0 3 * * *'): void
{
    DB::table(ScheduleModule::TASKS)->insert([
        'key' => sha1($label), 'label' => $label, 'type' => $type, 'command' => $type === 'exec' ? $label : "php artisan {$label}", 'description' => $description,
        'schedules' => json_encode([['expression' => $expression, 'timezone' => 'UTC']]),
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
    it('alerts once for a new exception group and again when it is reopened after being resolved, never for the resolution', function () {
        newExceptionGroup(str_repeat('a', 40));

        monitor();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);

        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 12:00:00']);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);

        updateExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 12:00:01']);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Reopened exception: RuntimeException']);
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
    // In the digest by default: covered on its own.
    beforeEach(fn () => config()->set(moduleKey('schedule').'.alerts.failing', ['severity' => 'immediate']));

    it('waits for the outcome of a run still running before recovering', function () {
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        monitor();

        alertRun('backup:run', 'running', '2026-03-01 11:59:00');
        monitorEveryMinute(6);

        expect(alertRow('schedule.failing'))->status->toBe('failing')
            ->and(json_decode(alertRow('schedule.failing')->alert, true)['ok_since'])->toBeNull();
    });

    it('closes a frequent task still running on every fifth run, and alerts again when it fails later', function () {
        alertTask('sync:run', expression: '*/5 * * * *');
        alertRun('sync:run', 'failed', '2026-03-01 12:00:00');
        monitorEveryMinute(5);

        foreach (['12:05', '12:10', '12:15'] as $at) {
            alertRun('sync:run', 'running', "2026-03-01 {$at}:00");
            monitor();
            DB::table(ScheduleModule::RUNS)->where('status', 'running')->update(['status' => 'success']);
            $this->travel(1)->minutes();
            monitorEveryMinute(4);
        }

        expect(alertRow('schedule.failing')->status)->toBe('closed');

        alertRun('sync:run', 'failed', '2026-03-01 12:20:00');
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: sync:run', '[Shop] Scheduled task failed: sync:run']);
    });

    it('keeps a task unknown during its first run', function () {
        alertTask('backup:run');
        alertRun('backup:run', 'running', '2026-03-01 11:59:00');
        monitor();

        expect(sentAlerts())->toBe([])
            ->and(alertRow('schedule.failing'))->toBeNull();
    });

    it('alerts for a failing scheduled task, and closes it once it recovers without a notification', function () {
        alertTask('backup:run');

        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        monitor();
        monitor();
        alertRun('backup:run', 'success', '2026-03-01 11:59:00');
        monitorEveryMinute(6);

        expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: backup:run'])
            ->and(alertRow('schedule.failing')->status)->toBe('closed');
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
        monitorEveryMinute(6);

        expect(alertRow('schedule.failing'))->status->toBe('failing')
            ->and(json_decode(alertRow('schedule.failing')->alert, true)['ok_since'])->toBeNull();
    });

});

describe('queues', function () {
    beforeEach(function () {
        config()->set(moduleKey('queue').'.stuck_after', ['*' => 60]);
        Queue::connection('database')->push(new QueueJob);
        $this->travel(2)->minutes();
    });

    it('alerts for a queue stuck for 15 minutes, with its report, and closes it without a notification', function () {
        monitorEveryMinute(15);

        expect(sentAlerts())->toBe([]);

        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default'])
            ->and(sentNotifications()[0]->promptUrl())->toBe('http://localhost/spyglass/api/overview?format=agent-markdown');

        DB::table('jobs')->delete();
        $this->travel(1)->minutes();
        monitorEveryMinute(6);

        expect(sentAlerts())->toHaveCount(1)
            ->and(alertRow('queue.stuck')->status)->toBe('closed');
    });

    describe('with a grace period of a minute', function () {
        beforeEach(fn () => config()->set(moduleKey('queue').'.alerts.stuck', ['grace' => 1]));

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
            $this->travel(1)->minutes();
            $stuck['value'] = null;
            monitor();

            expect(sentAlerts())->toBe([]);

            $stuck['value'] = true;
            monitor();
            $this->travel(1)->minutes();
            monitor();
            $stuck['value'] = null;
            monitorEveryMinute(6);

            expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default'])
                ->and(alertRow('queue.stuck')->status)->toBe('failing');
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

        it('does not alert for a stuck queue across a failed state read', function () {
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

        it('does not alert for a stuck queue on a run long after the first', function () {
            fakeQueueHeartbeat(new ArrayObject(['value' => true]));

            monitor();
            $this->travel(3)->minutes();
            monitor();

            expect(sentAlerts())->toBe([]);

            $this->travel(1)->minutes();
            monitor();

            expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);
        });

        it('does not alert for a stuck queue across a failed read', function () {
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
});

it('alerts for a health check in error for a minute, and sends nothing when it recovers sooner', function () {
    config()->set(moduleKey('health').'.alerts.error', true);
    config()->set(moduleKey('health').'.connections', []);
    config()->set(moduleKey('health').'.cache_stores', []);
    config()->set('app.debug', true);
    app()['env'] = 'production';

    try {
        monitor();
        config()->set('app.debug', false);
        monitor();

        expect(sentAlerts())->toBe([])
            ->and(alertRow('health.error')->status)->toBe('closed');

        config()->set('app.debug', true);
        monitorEveryMinute(2);
        config()->set('app.debug', false);
        monitorEveryMinute(6);
    } finally {
        // Rolling back migrations asks for confirmation in production.
        app()['env'] = 'testing';
    }

    expect(sentAlerts())->toBe(['[Shop] Health check in error: Debug mode'])
        ->and(alertRow('health.error')->status)->toBe('closed');
});

it('keeps each new security advisory for the digest, never as a check in error, and closes the one no longer applying', function () {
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
    $refresh($advisory('PKSA-aaaa'));
    monitorEveryMinute(6);

    expect(sentAlerts())->toBe([])
        ->and(DB::table('spyglass_alerts')->where('condition', 'health.advisories')->orderBy('id')->pluck('status')->all())->toBe(['failing', 'closed']);
});

it('alerts right away for a security advisory once its severity is immediate', function () {
    config()->set(moduleKey('health').'.advisories.enabled', true);
    config()->set(moduleKey('health').'.alerts.advisories', ['severity' => 'immediate']);
    Http::fake([Advisories::URL => Http::response(['advisories' => ['composer/semver' => [['advisoryId' => 'PKSA-aaaa', 'title' => 'Flaw', 'affectedVersions' => '>=0.0.1', 'severity' => 'high']]]])]);
    $this->artisan('spyglass:advisories')->assertSuccessful();

    monitor();

    expect(sentAlerts())->toBe(['[Shop] Security advisory for composer/semver: Flaw'])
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

it('alerts for a custom module health check in error', function () {
    config()->set(moduleKey('health').'.alerts.error', true);
    config()->set(moduleKey('health').'.connections', []);
    config()->set(moduleKey('health').'.cache_stores', []);
    config()->set('spyglass.modules.'.CheckedModule::class, ['enabled' => true]);
    CheckedModule::$checks = fn () => [new Check('payments', 'Payments', fn () => Result::error(message: "Gateway down\n#0 /app/Secret.php"))];

    monitorEveryMinute(2);

    expect(sentAlerts())->toBe(['[Shop] Health check in error: Payments'])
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
    it('alerts per job class at its first failed job, and sends no recovery', function () {
        config()->set(moduleKey('queue').'.alerts.failed_jobs', false);
        alertFailedJob('1', 'App\Jobs\SendInvoice');

        monitor();

        expect(sentAlerts())->toBe([]);

        config()->set(moduleKey('queue').'.alerts.failed_jobs', true);
        monitor();
        $this->travel(61)->minutes();
        monitorEveryMinute(6);

        expect(sentAlerts())->toBe(['[Shop] Failed jobs: App\Jobs\SendInvoice'])
            ->and(alertRow('queue.failed_jobs')->status)->toBe('closed');
    });

    it('sends a job class at most once per cooldown, while its failed jobs keep counting in the digest', function () {
        $failAt = function (string $at) {
            $this->travelTo(Date::parse($at, 'UTC'));
            alertFailedJob($at, 'App\Jobs\SyncCrm');
            monitor();
            $this->travel(61)->minutes();
            monitorEveryMinute(6);

            return count(sentAlerts());
        };

        expect($failAt('2026-03-09 18:00:00'))->toBe(1)
            ->and($failAt('2026-03-10 12:00:00'))->toBe(1)
            ->and($failAt('2026-03-10 21:00:00'))->toBe(2)
            ->and($failAt('2026-03-11 15:00:00'))->toBe(2);

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(digestLines(sentDigest()->open))->toBe([])
            ->and(sentDigest()->counts)->toBe(['App\Jobs\SyncCrm: 2 failed jobs']);
    });

    it('keeps a key cooling down for its configured cooldown, past the retention of the alerts', function () {
        config()->set(moduleKey('queue').'.alerts.failed_jobs', ['cooldown' => 2880]);
        $fail = function (string $uuid) {
            alertFailedJob($uuid, 'App\Jobs\SendInvoice');
            monitor();
            $this->travel(61)->minutes();
            monitorEveryMinute(6);
        };

        $fail('1');
        $this->travel(30)->hours();
        $fail('2');

        expect(sentAlerts())->toBe(['[Shop] Failed jobs: App\Jobs\SendInvoice'])
            ->and(alertRow('queue.failed_jobs')->status)->toBe('closed');

        $this->travel(17)->hours();
        $fail('3');

        expect(sentAlerts())->toHaveCount(2);
    });

    it('does not send again an alert stored before its start was', function () {
        $alert = ['subject' => 'Failed jobs: App\Jobs\SendInvoice', 'resolved' => 'No failed jobs', 'lines' => [], 'path' => null, 'prompt' => null, 'episode' => null, 'active_at' => null];
        DB::table('spyglass_alerts')->insert(['condition' => 'queue.failed_jobs', 'key_hash' => sha1('App\Jobs\SendInvoice'), 'key' => 'App\Jobs\SendInvoice', 'status' => 'failing', 'alert' => json_encode($alert), 'notified' => json_encode(['mail' => '2026-02-27 13:00:00.000']), 'evaluated_at' => '2026-03-01 11:59:00.000']);
        alertFailedJob('1', 'App\Jobs\SendInvoice');

        monitor();

        expect(sentAlerts())->toBe([])
            ->and(json_decode(alertRow('queue.failed_jobs')->alert, true)['since'])->toBe('2026-02-27 13:00:00.000');
    });

    it('alerts for a job class at its threshold behind more than 100 newer classes below theirs', function () {
        config()->set(moduleKey('queue').'.alerts.failed_jobs', ['threshold' => ['*' => 3, 'App\Jobs\Critical' => 1]]);
        alertFailedJob('critical', 'App\Jobs\Critical', '2026-03-01 11:58:00');
        foreach (range(1, 101) as $i) {
            alertFailedJob("busy{$i}", "App\Jobs\Busy{$i}", '2026-03-01 11:59:00');
        }

        monitor();
        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentAlerts())->toBe(['[Shop] Failed jobs: App\Jobs\Critical'])
            ->and(sentDigest()->counts)->toHaveCount(102)
            ->and(sentDigest()->counts)->toContain('App\Jobs\Critical: 1 failed job');
    });

    it('does not count failed jobs older than 15 minutes toward the threshold', function () {
        config()->set(moduleKey('queue').'.alerts.failed_jobs', ['threshold' => 3]);
        alertFailedJob('1', 'App\Jobs\SendInvoice', '2026-03-01 11:40:00');
        alertFailedJob('2', 'App\Jobs\SendInvoice', '2026-03-01 11:50:00');
        alertFailedJob('3', 'App\Jobs\SendInvoice');

        monitor();

        expect(sentAlerts())->toBe([]);
    });

    it('alerts at the threshold of the job class, as configured', function () {
        config()->set(moduleKey('queue').'.alerts.failed_jobs', ['threshold' => ['*' => 2, 'App\Jobs\Sync*' => 1]]);
        alertFailedJob('1', 'App\Jobs\SyncStock');
        alertFailedJob('2', 'App\Jobs\SendInvoice');

        monitor();

        expect(sentAlerts())->toBe(['[Shop] Failed jobs: App\Jobs\SyncStock']);

        alertFailedJob('3', 'App\Jobs\SendInvoice');
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Failed jobs: App\Jobs\SyncStock', '[Shop] Failed jobs: App\Jobs\SendInvoice']);
    });

    it('links the report of the latest failed job of the class', function () {
        config()->set(moduleKey('queue').'.alerts.failed_jobs', ['threshold' => 1]);
        alertFailedJob('old', 'App\Jobs\SendInvoice', '2026-03-01 11:30:00');
        alertFailedJob('latest', 'App\Jobs\SendInvoice', '2026-03-01 11:59:00');

        monitor();

        expect(sentNotifications()[0]->promptUrl())->toBe('http://localhost/spyglass/api/queue/failed-jobs/latest?format=agent-markdown');
    });

    it('keeps the latest classes when more than 100 failed in the last hour', function () {
        config()->set(moduleKey('queue').'.alerts.failed_jobs', ['threshold' => 1]);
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

    expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Failed jobs: App\Jobs\SendInvoice']);
});

it('alerts for log messages at critical and above, once enabled, and sends no recovery', function () {
    config()->set(moduleKey('logs').'.alerts.critical', true);
    $log = fn (string $level, string $message) => DB::table('spyglass_entries')->insert([
        'kind' => 'logs', 'fingerprint' => sha1($level.$message), 'tag' => $level, 'message' => $message, 'recorded_at' => Date::now('UTC')->format('Y-m-d H:i:s.v'),
    ]);
    $log('error', 'Payment declined');
    $log('critical', "Payment gateway down\nStack trace:\n#0 /app/Secret.php");

    monitor();
    $this->travel(61)->minutes();
    monitorEveryMinute(6);

    $this->artisan('spyglass:digest')->assertSuccessful();

    expect(sentAlerts())->toBe(['[Shop] Critical log: Payment gateway down'])
        ->and(alertRow('logs.critical')->status)->toBe('closed')
        ->and(sentDigest()->counts)->toBe(['Critical log: Payment gateway down: at least 1 entries']);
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

    it('reminds of a failing task with an immediate severity', function () {
        config()->set(moduleKey('schedule').'.alerts.failing', ['severity' => 'immediate']);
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

    it('tells every channel of a relapse after a resolution, even one down meanwhile', function () {
        $channels = recordingChannels();
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        $channels['broken'] = ['pager'];
        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 12:00:00']);
        monitor();
        $channels['broken'] = [];
        updateExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 12:00:01']);
        monitor();

        expect($channels['chat'])->toBe(['[Shop] New exception: RuntimeException', '[Shop] Reopened exception: RuntimeException'])
            ->and($channels['pager'])->toBe(['[Shop] New exception: RuntimeException', '[Shop] Reopened exception: RuntimeException']);
    });

    it('keeps a queue flapping within 5 minutes as one alert, and alerts again once it closed', function () {
        $channels = recordingChannels();
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));
        config()->set(moduleKey('queue').'.alerts.stuck', ['grace' => 0]);
        monitor();

        foreach ([false, true, false, true, false, true] as $value) {
            $stuck['value'] = $value;
            $this->travel(1)->minutes();
            monitor();
        }

        expect($channels['chat'])->toBe(['[Shop] Queue stuck: database / default']);

        $stuck['value'] = false;
        monitorEveryMinute(6);
        $stuck['value'] = true;
        monitor();

        expect($channels['chat'])->toBe(['[Shop] Queue stuck: database / default', '[Shop] Queue stuck: database / default']);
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
    beforeEach(fn () => config()->set(moduleKey('queue').'.alerts.stuck', ['grace' => 0]));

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
        config()->set(moduleKey('queue').'.alerts.stuck', ['grace' => 1]);
        fakeQueueHeartbeat($stuck = new ArrayObject(['value' => true]));
        monitorEveryMinute(2);

        $stuck['value'] = 'gone';
        $this->travel(20)->hours();
        monitor();
        $this->travel(5)->hours();
        $stuck['value'] = true;
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default'])
            ->and(DB::table('spyglass_alerts')->value('status'))->toBe('pending');
    });

    it('keeps an open alert across a scheduler outage longer than the expiry, and closes it once it recovers', function () {
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        $this->travel(25)->hours();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(6);

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api'])
            ->and(alertRow('alerting.down')->status)->toBe('closed');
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

    it('does not alert for a stuck queue across an outage', function () {
        config()->set(moduleKey('queue').'.alerts.stuck', ['grace' => 1]);
        fakeQueueHeartbeat(new ArrayObject(['value' => true]));
        monitor();

        $this->travel(25)->hours();
        monitor();

        expect(sentAlerts())->toBe([]);

        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);
    });

    it('settles a key when the monitor runs less often', function () {
        config()->set('spyglass.schedule_monitor', 5);
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();
        AlertingModule::$results = ['api' => false];
        monitor();

        expect(alertRow('alerting.down')->status)->toBe('failing');

        $this->travel(5)->minutes();
        monitor();

        expect(alertRow('alerting.down')->status)->toBe('closed');
    });

    it('restarts the settling of a key across an outage', function () {
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(4);

        $this->travel(25)->hours();
        monitorEveryMinute(5);

        expect(alertRow('alerting.down')->status)->toBe('failing');

        monitor();

        expect(alertRow('alerting.down')->status)->toBe('closed');
    });

    it('closes a task still running on the first run after an outage once its run succeeds', function () {
        config()->set(moduleKey('schedule').'.alerts.failing', ['severity' => 'immediate']);
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        monitor();

        $this->travel(25)->hours();
        alertRun('backup:run', 'running', '2026-03-02 12:59:00');
        monitor();
        $this->travel(1)->minutes();
        alertRun('backup:run', 'success', '2026-03-02 13:00:00');
        monitorEveryMinute(6);

        expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: backup:run'])
            ->and(alertRow('schedule.failing')->status)->toBe('closed');
    });

    it('keeps alerting while the alerts cannot be deleted', function () {
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        failAlertDeletes();
        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 11:59:30']);
        newExceptionGroup(str_repeat('b', 40), ['tag' => LogicException::class]);
        monitorEveryMinute(7);

        expect(sentAlerts())->toBe([
            '[Shop] New exception: RuntimeException',
            '[Shop] New exception: LogicException',
        ])->and($this->spyglassErrors)->not->toBe([]);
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
        return new AlertNotification('exceptions.new', [
            'subject' => 'New exception: RuntimeException',
            'resolved' => 'Exception resolved: RuntimeException',
            'message' => 'Boom',
            'lines' => ['Location: app/Foo.php:1'],
            'path' => 'exceptions/'.str_repeat('a', 40),
            'prompt' => 'exceptions/'.str_repeat('a', 40).'?format=agent-markdown',
        ], $kind);
    }

    it('links the mail to the dashboard page and its report for a coding agent', function () {
        $mail = exceptionAlert()->toMail(new AnonymousNotifiable);
        $html = (string) $mail->render();

        expect($mail->subject)->toBe('[Shop] New exception: RuntimeException')
            ->and($mail->level)->toBe('error')
            ->and($html)->toContain('New alert</h1>', 'New exception: RuntimeException</a>', 'Boom</div>', 'Location</td>', 'app/Foo.php:1</td>', 'exceptions.new')
            ->and($html)->toContain('href="http://localhost/spyglass/exceptions/'.str_repeat('a', 40).'"')
            ->and($html)->toContain('href="http://localhost/spyglass/api/exceptions/'.str_repeat('a', 40).'?format=agent-markdown"')
            ->and($html)->toContain('href="http://localhost/spyglass/alerts"');
    });

    it('shows a message in the mail as it is, never as markup', function () {
        $message = 'Undefined __key__ [reset](https://evil.test) <b>now</b>';
        $alert = new AlertNotification('exceptions.new', [...exceptionAlert()->alert, 'subject' => $message, 'message' => $message, 'lines' => [$message]], NotificationKind::Failing);
        $row = ['title' => $message, 'note' => null, 'path' => null];
        $digest = new DigestNotification([$row], ["Critical log: {$message}: at least 2 entries"], [$row], 0);

        foreach ([$alert, $digest] as $notification) {
            expect((string) $notification->toMail(new AnonymousNotifiable)->render())
                ->toContain('Undefined __key__ [reset](https://evil.test) &lt;b&gt;now&lt;/b&gt;')
                ->not->toContain('href="https://evil.test"');
        }
    });

    it('lists the digest in the mail by section, without the empty ones', function () {
        $html = (string) (new DigestNotification([['title' => 'Queue stuck: emails', 'note' => 'since Mar 1, 12:00 UTC', 'path' => 'queue?queue=emails']], ['App\Jobs\SyncCrm: 4 failed jobs'], [], 1))->toMail(new AnonymousNotifiable)->render();

        expect($html)->toContain('Daily digest</h1>', '1 open, 0 resolved', 'href="http://localhost/spyglass/queue?queue=emails"', 'since Mar 1, 12:00 UTC</span>', 'App\Jobs\SyncCrm</td>', '4 failed jobs</td>', '1 muted key<', 'href="http://localhost/spyglass/alerts"')
            ->not->toContain('Resolved since the last digest');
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
            $sent = json_encode([$notification->toArray(new AnonymousNotifiable), (string) $notification->toMail(new AnonymousNotifiable)->render()]);

            return str_contains($sent, 'Boom') && ! str_contains($sent, 'Secret') && ! str_contains($sent, 'secret');
        });
    });
});

describe('custom modules', function () {
    beforeEach(fn () => config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]));

    it('keeps every recovery for the digest when a key fails again before it, sent or not', function () {
        AlertingModule::$grace = 2;
        $fail = fn () => AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        $ok = fn () => AlertingModule::$results = ['api' => false];

        $fail();
        monitorEveryMinute(3);
        $ok();
        monitorEveryMinute(6);
        $fail();
        monitorEveryMinute(1);
        $ok();
        monitorEveryMinute(1);
        $fail();
        monitorEveryMinute(3);

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] Deploy failed: api'])
            ->and(digestLines(sentDigest()->open))->toBe(['Deploy failed: api (since Mar 1, 12:11 UTC)'])
            ->and(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api (2 times, failed for ~4m in total, first from Mar 1, 12:00 UTC, 1 not notified)'])
            ->and(alertRow('alerting.down')->status)->toBe('failing')
            ->and(json_decode(alertRow('alerting.down')->alert, true)['recovered'])->toBe([]);
    });

    it('keeps a recovery closed while the digest is sent, for the next digest', function () {
        $alert = new Alert('Deploy failed: api', 'Deploy recovered: api');
        AlertingModule::$grace = 2;
        AlertingModule::$results = ['api' => $alert];
        monitorEveryMinute(3);
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(6);
        // Between the digest's read and its cleanup, the key fails again and recovers within its grace period.
        AlertingModule::$conditions = [new Condition('down', fn () => AlertingModule::$results, grace: 2, counts: function () use ($alert) {
            AlertingModule::$results = ['api' => $alert];
            app(Monitor::class)->run();
            $this->travel(1)->minutes();
            AlertingModule::$results = ['api' => false];
            app(Monitor::class)->run();

            return [];
        })];

        $this->artisan('spyglass:digest')->assertSuccessful();
        AlertingModule::$conditions = null;
        Notification::fake();
        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api (failed for ~1m from Mar 1, 12:09 UTC, not notified)'])
            ->and(alertRow('alerting.down'))->toBeNull();
    });

    it('ignores a cooldown on a condition with a state, keeping its recoveries across an unknown relapse', function () {
        config()->set('spyglass.modules.'.AlertingModule::class.'.alerts.down', ['grace' => 2, 'cooldown' => 1440]);
        $fail = fn () => AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];

        $fail();
        monitorEveryMinute(3);
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(6);
        $fail();
        monitorEveryMinute(1);
        AlertingModule::$results = [];
        monitor();

        expect(alertRow('alerting.down')->status)->toBe('pending');

        $this->travel(1441)->minutes();
        $fail();
        monitorEveryMinute(3);
        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] Deploy failed: api'])
            ->and(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api (failed for ~3m from Mar 1, 12:00 UTC)'])
            ->and((new Condition('down', fn () => [], cooldown: 60))->cooldown)->toBeNull();
    });

    it('sends once a key that starts failing during its cooldown and still fails when it expires', function () {
        AlertingModule::$conditions = [new Condition('down', fn () => AlertingModule::$results, recovery: false, cooldown: 30)];
        $fail = fn () => AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];

        $fail();
        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(6);
        $fail();
        monitorEveryMinute(20);

        expect(sentAlerts())->toHaveCount(1);

        monitorEveryMinute(20);

        expect(sentAlerts())->toHaveCount(2)
            ->and(sentNotifications()[1]->toArray(new AnonymousNotifiable)['state'])->toBe('failing');
    });

    it('forgets the recoveries older than two days when no digest reports them', function () {
        $cycle = function () {
            AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
            monitor();
            AlertingModule::$results = ['api' => false];
            monitorEveryMinute(6);
            $this->travel(30)->hours();
        };

        $cycle();
        $cycle();
        $cycle();

        // The first, closed at 2026-03-01 12:05, is past the two days.
        expect(array_column(json_decode(alertRow('alerting.down')->alert, true)['recovered'], 'closed_at'))->toBe(['2026-03-02 18:11:00.000', '2026-03-04 00:17:00.000']);
    });

    it('carries the recoveries of a key kept closed when its cooldown expires', function () {
        AlertingModule::$conditions = [new Condition('down', fn () => AlertingModule::$results, recovery: false, cooldown: 60)];
        $recovery = ['resolved' => 'Deploy recovered: api', 'path' => null, 'since' => null, 'ok_since' => '2026-03-01 10:00:00.000', 'closed_at' => '2026-03-01 10:00:00.000', 'unsent' => false];
        $alert = ['subject' => 'Deploy failed: api', 'resolved' => 'Deploy recovered: api', 'lines' => [], 'path' => null, 'prompt' => null, 'episode' => null, 'active_at' => null, 'recovered' => [$recovery]];
        DB::table('spyglass_alerts')->insert(['condition' => 'alerting.down', 'key_hash' => sha1('api'), 'key' => 'api', 'status' => 'closed', 'alert' => json_encode($alert), 'notified' => json_encode(['mail' => '2026-03-01 10:00:00.000']), 'evaluated_at' => '2026-03-01 11:59:00.000']);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];

        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api'])
            ->and(json_decode(alertRow('alerting.down')->alert, true)['recovered'])->toEqual([$recovery]);
    });

    it('reads the mute of a key on the write connection before a send', function () {
        app(Mutes::class)->mute('alerting.down', 'api', null, 'Deploy failed: api');
        $connection = app(Spyglass::class)->connection();
        // A replica without the mute, nor the table.
        $connection->setReadPdo(new PDO('sqlite::memory:'));

        try {
            expect(app(Mutes::class)->muted('alerting.down', sha1('api')))->toBeTrue();
        } finally {
            $connection->setReadPdo(null);
        }
    });

    it('retries the cleanup of the digest on a locked database, and cleans the other keys when one fails', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api'), 'web' => new Alert('Deploy failed: web', 'Deploy recovered: web')];
        monitor();
        AlertingModule::$results = ['api' => false, 'web' => false];
        monitorEveryMinute(6);
        $api = alertRow('alerting.down')->id;
        $locked = 0;
        app(Spyglass::class)->connection()->beforeExecuting(function (string $query, array $bindings) use ($api, &$locked) {
            if (str_starts_with($query, 'delete') && str_contains($query, 'spyglass_alerts')) {
                if ($locked++ === 0) {
                    throw new RuntimeException('database is locked');
                }

                if ($bindings === [$api]) {
                    throw new RuntimeException('Disk full');
                }
            }
        });

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentDigest()->resolved)->toHaveCount(2)
            ->and(DB::table('spyglass_alerts')->pluck('key')->all())->toBe(['api'])
            ->and(array_column($this->spyglassErrors, 'message'))->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('Spyglass could not forget a recovery the digest reported: Disk full');
        $this->spyglassErrors = [];
    });

    it('cleans the other keys of the digest when a reader keeps SQLite from committing one', function () {
        $file = tempnam(sys_get_temp_dir(), 'spyglass');
        config()->set('database.connections.'.app(Spyglass::class)->connectionName(), ['driver' => 'sqlite', 'database' => $file, 'busy_timeout' => 0, 'journal_mode' => 'delete']);
        DB::purge();

        try {
            (require __DIR__.'/../database/migrations/create_spyglass_tables.php')->up();
            (require __DIR__.'/../database/migrations/create_spyglass_alert_mutes_table.php')->up();
            AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api'), 'web' => new Alert('Deploy failed: web', 'Deploy recovered: web')];
            monitor();
            AlertingModule::$results = ['api' => false, 'web' => false];
            monitorEveryMinute(6);
            $reader = new PDO("sqlite:{$file}");
            $first = null;
            DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($reader, &$first) {
                if (! str_starts_with($query, 'delete') || ! str_contains($query, 'spyglass_alerts')) {
                    return;
                }

                if ($first === null) {
                    $first = $bindings;
                    $reader->beginTransaction();
                    $reader->query('select count(*) from spyglass_alerts')->fetchAll();
                } elseif ($bindings !== $first && $reader->inTransaction()) {
                    $reader->rollBack();
                }
            });

            $this->artisan('spyglass:digest')->assertSuccessful();

            expect(DB::table('spyglass_alerts')->pluck('key')->all())->toBe(['api'])
                ->and(array_column($this->spyglassErrors, 'message'))->toHaveCount(1)
                ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not forget a recovery the digest reported');
            $this->spyglassErrors = [];
        } finally {
            DB::purge();
            unlink($file);
        }
    })->skip(fn () => DB::connection()->getDriverName() !== 'sqlite', 'Only SQLite fails a commit because of a reader.');

    it('reports a recovery 1.0 still owed to a channel when the digest runs before the monitor', function () {
        DB::table('spyglass_alerts')->insert(['condition' => 'alerting.down', 'key_hash' => sha1('api'), 'key' => 'api', 'status' => 'resolved', 'alert' => json_encode(['subject' => 'Deploy failed: api', 'resolved' => 'Deploy recovered: api', 'lines' => [], 'path' => null, 'prompt' => null, 'episode' => null, 'active_at' => null]), 'notified' => '{}', 'evaluated_at' => '2026-02-27 10:00:00.000']);

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api'])
            ->and(alertRow('alerting.down'))->toBeNull();
    });

    it('reads the alerts of the digest on the primary', function () {
        DB::table('spyglass_alerts')->insert(['condition' => 'alerting.down', 'key_hash' => sha1('api'), 'key' => 'api', 'status' => 'resolved', 'alert' => json_encode(['subject' => 'Deploy failed: api', 'resolved' => 'Deploy recovered: api', 'lines' => [], 'path' => null, 'prompt' => null, 'episode' => null, 'active_at' => null]), 'notified' => '{}', 'evaluated_at' => '2026-02-27 10:00:00.000']);
        $connection = app(Spyglass::class)->connection();
        $connection->setReadPdo($connection->getPdo());
        $reads = [];
        $connection->listen(function (QueryExecuted $query) use (&$reads) {
            if ($query->readWriteType === 'read' && str_contains($query->sql, 'spyglass_alerts')) {
                $reads[] = $query->sql;
            }
        });

        try {
            $this->artisan('spyglass:digest')->assertSuccessful();
        } finally {
            $connection->setReadPdo(null);
        }

        expect($reads)->toBe([])
            ->and(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api']);
    })->skip(! property_exists(QueryExecuted::class, 'readWriteType'), 'Laravel does not tell the reads of a query yet');

    it('reports in the digest a recovery 1.0 still owed to a channel', function () {
        DB::table('spyglass_alerts')->insert(['condition' => 'alerting.down', 'key_hash' => sha1('api'), 'key' => 'api', 'status' => 'resolved', 'alert' => json_encode(['subject' => 'Deploy failed: api', 'resolved' => 'Deploy recovered: api', 'lines' => [], 'path' => null, 'prompt' => null, 'episode' => null, 'active_at' => null]), 'notified' => '{}', 'evaluated_at' => '2026-02-27 10:00:00.000']);

        monitor();
        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api'])
            ->and(alertRow('alerting.down'))->toBeNull();
    });

    it('keeps alerting and sends the digest without the mutes table', function () {
        $this->dropTable(Mutes::TABLE);
        AlertingModule::$grace = 1;
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];

        monitorEveryMinute(3);
        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api'])
            ->and(digestLines(sentDigest()->open))->toBe(['Deploy failed: api (since Mar 1, 12:00 UTC)'])
            ->and(collect($this->spyglassErrors)->pluck('message')->unique()->values()->all())->each->toStartWith('Spyglass could not');
        $this->spyglassErrors = [];
    });

    it('does not send a key muted while the run evaluates', function () {
        AlertingModule::$results = function () {
            app(Mutes::class)->mute('alerting.down', 'api', null, 'Deploy failed: api');

            return ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        };

        monitor();

        expect(sentAlerts())->toBe([]);
    });

    it('keeps the cooldown of a pending key read as unknown', function () {
        $results = fn () => AlertingModule::$results;
        AlertingModule::$conditions = [new Condition('down', $results, grace: 2, recovery: false, cooldown: 1440)];
        $fail = fn () => AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];

        $fail();
        monitorEveryMinute(3);
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(6);
        $fail();
        monitorEveryMinute(1);
        AlertingModule::$results = [];
        monitor();

        expect(alertRow('alerting.down')->status)->toBe('closed');

        $fail();
        monitorEveryMinute(3);

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api']);
    });

    it('alerts for a condition a custom module declares, and closes it once it recovers', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api', ['Release: 42'], 'deploys/api')];
        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(6);

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api'])
            ->and(sentNotifications()[0]->lines())->toBe(['Release: 42'])
            ->and(sentNotifications()[0]->url())->toBe('http://localhost/spyglass/deploys/api')
            ->and(alertRow('alerting.down')->status)->toBe('closed');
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

        [$failing] = sentNotifications();

        expect($failing->subject())->toBe('[Shop] Deploy failed: api')
            ->and($failing->lines())->toBe(['Release 42', str_repeat('x', 200).'…'])
            ->and(json_decode(alertRow('alerting.down')->alert, true)['resolved'])->toBe('Deploy recovered: api')
            ->and(json_encode($failing->toArray(new AnonymousNotifiable)).alertRow('alerting.down')->alert)->not->toContain('Secret');
    });

    it('alerts for a custom condition with a grace period only once it failed for it', function () {
        AlertingModule::$grace = 1;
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

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] New exception: RuntimeException'])
            ->and(alertRow('alerting.down')->status)->toBe('failing')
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

        expect(sentAlerts())->toBe(['[Shop] alerting.down: api'])
            ->and(json_decode(alertRow('alerting.down')->alert, true)['resolved'])->toBe('alerting.down: api');
    });

    it('sends at most 10 lines of a custom alert', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api', array_map(fn (int $i) => "Line {$i}", range(1, 15)))];
        monitor();

        expect(sentNotifications()[0]->lines())->toBe(array_map(fn (int $i) => "Line {$i}", range(1, 10)));
    });

    it('resolves a key after 5 minutes read ok, restarted by an unknown reading', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(4);
        AlertingModule::$results = ['api' => null];
        monitorEveryMinute(1);
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(5);

        expect(alertRow('alerting.down')->status)->toBe('failing');

        monitor();

        expect(alertRow('alerting.down')->status)->toBe('closed')
            ->and(sentAlerts())->toBe(['[Shop] Deploy failed: api']);
    });

    it('restarts the settling of a key left out, and continues the alert of a key failing again meanwhile', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(4);
        AlertingModule::$results = [];
        monitorEveryMinute(1);
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(4);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        expect(json_decode(alertRow('alerting.down')->alert, true)['ok_since'])->toBeNull()
            ->and(sentAlerts())->toBe(['[Shop] Deploy failed: api']);
    });

    it('sends nothing for a key that recovers within its grace period', function () {
        AlertingModule::$grace = 5;
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitorEveryMinute(5);
        AlertingModule::$results = ['api' => false];
        monitor();

        expect(sentAlerts())->toBe([])
            ->and(alertRow('alerting.down')->status)->toBe('closed');
    });

    it('alerts once a key failed for its whole grace period', function () {
        config()->set('spyglass.modules.'.AlertingModule::class.'.alerts.down', ['grace' => 3]);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitorEveryMinute(3);

        expect(sentAlerts())->toBe([])
            ->and(alertRow('alerting.down')->status)->toBe('pending');

        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api']);
    });

    it('keeps an alert of the digest severity for the digest', function () {
        config()->set('spyglass.modules.'.AlertingModule::class.'.alerts.down', ['severity' => 'digest']);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        expect(sentAlerts())->toBe([])
            ->and(alertRow('alerting.down')->status)->toBe('failing');
    });

    it('turns off a condition whose option is an array with enabled false', function () {
        config()->set('spyglass.modules.'.AlertingModule::class.'.alerts.down', ['enabled' => false, 'grace' => 3]);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        expect(alertRow('alerting.down'))->toBeNull();
    });

    it('keeps the alerts of a custom condition that throws, and evaluates the others', function () {
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();

        AlertingModule::$results = fn () => throw new RuntimeException('Deploys down');
        newExceptionGroup(str_repeat('a', 40));
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api', '[Shop] New exception: RuntimeException'])
            ->and(alertRow('alerting.down')->status)->toBe('failing')
            ->and($this->spyglassErrors)->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('alerting.down');
        $this->spyglassErrors = [];
    });

    it('does not alert for a custom condition across a run whose module could not declare its conditions', function () {
        AlertingModule::$grace = 1;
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

describe('live channels', function () {
    beforeEach(function () {
        Sleep::fake();
        $this->http = app('spyglass.http')->preventStrayRequests();
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com', 'telegram' => ['token' => '1:secret', 'chat' => '-100'], 'google_chat' => 'https://chat.googleapis.com/v1/spaces/A/messages?key=k&token=secret']);
        $this->telegram = ['*/sendMessage' => Factory::response(['ok' => true, 'result' => ['message_id' => 7]]), '*/editMessageText' => Factory::response(['ok' => true])];
        $this->fail = fn () => AlertingModule::$results = ['api' => new Alert('Deploy failed: <api>', 'Deploy recovered: <api>', ['Release: 42'], 'deploys/api', message: '<users/all> timeout')];
        $this->sent = fn (string $path) => $this->http->recorded(fn ($request) => str_contains($request->url(), $path))->map(fn (array $pair) => $pair[0]->data())->values()->all();
        ($this->fail)();
    });

    it('sends an alert to the live channels instead of the mail, and marks its message once it resolves', function () {
        $this->http->fake([...$this->telegram, 'chat.googleapis.com/*' => Factory::response(['name' => 'spaces/A/messages/B'])]);

        monitorEveryMinute(2);
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(10);

        [$message] = ($this->sent)('/bot1:secret/sendMessage');
        [$edit] = ($this->sent)('/bot1:secret/editMessageText');
        [$card, $reply] = ($this->sent)('messageReplyOption=REPLY_MESSAGE_FALLBACK_TO_NEW_THREAD');

        expect(sentAlerts())->toBe([])
            ->and($this->http->recorded())->toHaveCount(4)
            ->and($message)->toMatchArray(['chat_id' => '-100', 'parse_mode' => 'HTML', 'text' => "🔴 <b>[Shop] Deploy failed: &lt;api&gt;</b>\n&lt;users/all&gt; timeout\nRelease: 42\n<i>alerting.down · testing</i>"])
            ->and($message['reply_markup']['inline_keyboard'])->toBe([[['text' => 'Open in Spyglass', 'url' => 'http://localhost/spyglass/deploys/api'], ['text' => 'Mute', 'url' => 'http://localhost/spyglass/alerts']]])
            ->and($edit)->toMatchArray(['message_id' => 7, 'text' => "✅ <b>[Shop] Deploy recovered: &lt;api&gt;</b>\nFailed for ~2m, from Mar 1, 12:00 UTC to Mar 1, 12:02 UTC\n<i>alerting.down · testing</i>"])
            ->and($edit['reply_markup']['inline_keyboard'][0])->toHaveCount(1)
            ->and($card['fallbackText'])->toBe('[Shop] Deploy failed: <api>')
            ->and($card['cardsV2'][0]['card']['sections'][0]['widgets'][0]['textParagraph']['text'])->toContain('<br>&lt;users/all&gt; timeout<br>')
            ->and($reply['fallbackText'])->toBe('[Shop] Deploy recovered: <api>')
            ->and($reply['thread'])->toBe($card['thread'])
            ->and(alertRow('alerting.down')->status)->toBe('closed');
    });

    it('starts a new thread for a key failing again', function () {
        $this->http->fake(['*' => Factory::response(['result' => ['message_id' => 7]])]);

        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(7);
        ($this->fail)();
        monitor();

        $threads = array_column(array_column(($this->sent)('chat.googleapis.com'), 'thread'), 'threadKey');

        expect($threads)->toHaveCount(3)->and($threads[1])->toBe($threads[0])->and($threads[2])->not->toBe($threads[0]);
    });

    it('retries a failed send and a failed edit on the next run, without keeping the other channel, nor logging a token', function () {
        $down = true;
        $this->http->fake(['api.telegram.org/*' => function ($request) use (&$down) {
            throw_if($down && str_contains($request->url(), 'sendMessage'), new ConnectionException("cURL error 28: Timeout for {$request->url()}"));

            return $down ? Factory::response(['description' => 'Too Many Requests'], 429) : Factory::response(['result' => ['message_id' => 7]]);
        }, 'chat.googleapis.com/*' => Factory::response([])]);

        monitor();
        expect(($this->sent)('chat.googleapis.com'))->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toBe('Spyglass could not send an alert on the [telegram] channel: No answer: cURL error 28: Timeout for [url]');

        $down = false;
        monitorEveryMinute(1);
        $down = true;
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(8);

        expect(($this->sent)('editMessageText'))->toHaveCount(3)
            // Kept for the message still to mark.
            ->and(json_decode(alertRow('alerting.down')->alert, true)['closing'][0]['messages'])->toBe(['telegram' => ['7']]);

        $this->artisan('spyglass:digest')->assertSuccessful();
        $down = false;
        monitorEveryMinute(3);

        expect(($this->sent)('editMessageText'))->toHaveCount(4)
            ->and(($this->sent)('chat.googleapis.com'))->toHaveCount(2)
            ->and(alertRow('alerting.down'))->toBeNull()
            ->and(json_encode(array_column($this->spyglassErrors, 'message')).json_encode(array_map(fn ($error) => (string) ($error->context['exception'] ?? ''), $this->spyglassErrors)))->not->toContain('secret');
        $this->spyglassErrors = [];
    });

    it('sends an alert without its buttons when Telegram refuses their links', function () {
        $this->http->fake(['api.telegram.org/*' => fn ($request) => isset($request['reply_markup'])
            ? Factory::response(['description' => "Bad Request: inline keyboard button URL 'http://localhost/spyglass' is invalid: Wrong HTTP URL"], 400)
            : Factory::response(['result' => ['message_id' => 7]]), 'chat.googleapis.com/*' => Factory::response([])]);

        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(7);

        expect(($this->sent)('sendMessage'))->toHaveCount(2)
            ->and(($this->sent)('editMessageText'))->toHaveCount(2)
            ->and(($this->sent)('editMessageText')[1])->toMatchArray(['message_id' => 7])->not->toHaveKey('reply_markup');
    });

    it('gives up on a message the chat refuses to edit', function () {
        $this->http->fake([...$this->telegram, '*/editMessageText' => Factory::response(['description' => 'Bad Request: message to edit not found'], 400), 'chat.googleapis.com/*' => Factory::response([])]);

        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(10);

        expect(($this->sent)('editMessageText'))->toHaveCount(1)
            ->and($this->spyglassErrors[0]->message)->toContain('[telegram] channel: Answered 400: Bad Request: message to edit not found');
        $this->spyglassErrors = [];
    });

    it('marks an exception once resolved, never a failed job that only stopped failing', function () {
        $this->http->fake([...$this->telegram, 'chat.googleapis.com/*' => Factory::response([])]);
        AlertingModule::$results = [];
        newExceptionGroup(str_repeat('a', 40));
        alertFailedJob('1', 'App\Jobs\SendInvoice');
        monitor();
        updateExceptionGroup(str_repeat('a', 40), ['resolved_at' => '2026-03-01 12:00:30']);
        $this->travel(61)->minutes();
        monitorEveryMinute(7);

        expect(($this->sent)('sendMessage'))->toHaveCount(2)
            ->and(array_column(($this->sent)('editMessageText'), 'text'))->toHaveCount(1)
            ->and(($this->sent)('editMessageText')[0]['text'])->toStartWith('✅ <b>[Shop] Exception resolved: RuntimeException</b>')
            ->and(alertRow('exceptions.new'))->toBeNull();
    });

    it('keeps the mail while Telegram lacks its token or its chat', function (array $route) {
        $this->http->fake();
        config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com', 'telegram' => $route, 'google_chat' => null]);

        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: <api>']);
        $this->http->assertNothingSent();
    })->with([[['token' => null, 'chat' => null]], [['token' => '1:secret', 'chat' => null]]]);

    it('hides the tokens from the tracing of the HTTP client and from the errors', function (string $channel, string $error) {
        [$bot, $key, $token] = ['1234567890:'.str_repeat('b', 35), str_repeat('k', 39), str_repeat('t', 42).'%3D'];
        config()->set('spyglass.alerts.channels', ['telegram' => ['token' => $bot, 'chat' => '-100'], 'google_chat' => "https://chat.googleapis.com/v1/spaces/A/messages?key={$key}&token={$token}"]);
        config()->set('spyglass.alerts.channels', Arr::only(config('spyglass.alerts.channels'), $channel));
        $traced = [];
        app('events')->listen([RequestSending::class, ResponseReceived::class, ConnectionFailed::class], function (object $event) use (&$traced) {
            $traced[] = $event->request->url();
        });
        Http::globalRequestMiddleware(function ($request) use (&$traced) {
            $traced[] = (string) $request->getUri();

            return $request;
        });
        $this->http->fake(['api.telegram.org/*' => Factory::response(['description' => "Unauthorized {$bot}"], 401), 'chat.googleapis.com/*' => Factory::response(['error' => ['message' => "Invalid {$key} ".rawurldecode($token)]], 403)]);
        $ignore = ini_set('zend.exception_ignore_args', '0');

        try {
            monitor();
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignore);
        }

        $strings = [];

        foreach ($this->spyglassErrors as $logged) {
            $args = array_column($logged->context['exception']->getTrace(), 'args');
            array_walk_recursive($args, function (mixed $arg) use (&$strings) {
                $strings[] = is_string($arg) ? $arg : '';
            });
        }

        $traces = implode("\n", $strings);

        expect($traced)->toBe([])
            ->and(array_column($this->spyglassErrors, 'message'))->toBe(["Spyglass could not send an alert on the [{$channel}] channel: {$error}"])
            ->and($traces)->toContain('alerting.down')->not->toContain($bot)->not->toContain($key)->not->toContain($token);
        $this->spyglassErrors = [];
    })->with([['telegram', 'Answered 401: Unauthorized [secret]'], ['google_chat', 'Answered 403: Invalid [secret] [secret]']]);

    it('leaves a channel that does not answer to the next run, with time for the others', function () {
        $tried = 0;
        $this->http->fake(['api.telegram.org/*' => function () use (&$tried) {
            $tried++;
            $this->travel(10)->seconds();

            throw new ConnectionException('Timeout');
        }, 'chat.googleapis.com/*' => Factory::response([])]);
        AlertingModule::$results = array_map(fn (int $key) => new Alert("Failed: {$key}", 'Recovered'), range(1, 40));

        monitor();

        expect(($this->sent)('chat.googleapis.com'))->toHaveCount(40)
            ->and($tried)->toBe(3);
        $this->spyglassErrors = [];
    });

    it('sends one message a second to Google Chat, and the others on the next run once it refuses one', function () {
        $slept = [];
        Sleep::whenFakingSleep(function ($duration) use (&$slept) {
            $slept[] = $duration->totalSeconds;
        });
        $limited = false;
        config()->set('spyglass.alerts.channels.telegram', null);
        $this->http->fake(['*' => function () use (&$limited) {
            return $limited ? Factory::response(['error' => ['message' => 'Resource has been exhausted']], 429) : Factory::response([]);
        }]);
        AlertingModule::$results = array_map(fn (int $key) => new Alert("Failed: {$key}", 'Recovered'), [1, 2]);

        monitor();
        expect(($this->sent)('chat.googleapis.com'))->toHaveCount(2)->and($slept[1])->toBeGreaterThan(0.5)->toBeLessThanOrEqual(1.0);

        $limited = true;
        AlertingModule::$results = array_map(fn (int $key) => new Alert("Failed: {$key}", 'Recovered'), range(1, 5));
        monitor();
        expect(($this->sent)('chat.googleapis.com'))->toHaveCount(3);

        $limited = false;
        monitor();
        expect(($this->sent)('chat.googleapis.com'))->toHaveCount(6);
        $this->spyglassErrors = [];
    });

    it('marks the message of an alert with its own recovery when the key fails again before', function () {
        $down = false;
        $ids = [7, 8];
        $this->http->fake(['*/sendMessage' => function () use (&$ids) {
            return Factory::response(['result' => ['message_id' => array_shift($ids)]]);
        }, '*/editMessageText' => function () use (&$down) {
            return Factory::response([], $down ? 503 : 200);
        }, 'chat.googleapis.com/*' => Factory::response([])]);

        monitor();
        $down = true;
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(6);
        AlertingModule::$results = ['api' => new Alert('Rollback failed', 'Rollback recovered')];
        monitor();
        $down = false;
        monitorEveryMinute(2);
        $edits = ($this->sent)('editMessageText');

        expect(end($edits))->toMatchArray(['message_id' => 7])
            ->and(end($edits)['text'])->toContain('Deploy recovered: &lt;api&gt;')->toContain('from Mar 1, 12:00 UTC to Mar 1, 12:00 UTC')
            ->and(alertRow('alerting.down')->status)->toBe('failing');

        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(7);
        $new = array_slice(($this->sent)('editMessageText'), count($edits));

        expect($new)->toHaveCount(1)
            ->and($new[0])->toMatchArray(['message_id' => 8])
            ->and($new[0]['text'])->toContain('Rollback recovered');
        $this->spyglassErrors = [];
    });

    it('keeps the messages to mark while their channel is not configured', function () {
        $this->http->fake([...$this->telegram, 'chat.googleapis.com/*' => Factory::response([])]);
        $telegram = config('spyglass.alerts.channels.telegram');

        monitor();
        config()->set('spyglass.alerts.channels.telegram', null);
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(8);
        expect(($this->sent)('editMessageText'))->toBe([]);

        config()->set('spyglass.alerts.channels.telegram', $telegram);
        monitorEveryMinute(2);

        expect(($this->sent)('editMessageText'))->toHaveCount(1)
            ->and(($this->sent)('chat.googleapis.com'))->toHaveCount(2);
    });

    it('reads the messages to mark on the write connection', function () {
        $this->http->fake([...$this->telegram, 'chat.googleapis.com/*' => Factory::response([])]);
        monitor();
        AlertingModule::$results = ['api' => false];
        monitorEveryMinute(5);
        $connection = app(Spyglass::class)->connection();
        // A replica without any table: what else reads it fails.
        $connection->setReadPdo(new PDO('sqlite::memory:'));

        try {
            monitorEveryMinute(3);
        } finally {
            $connection->setReadPdo(null);
        }

        expect(($this->sent)('chat.googleapis.com'))->toHaveCount(2)
            ->and(($this->sent)('editMessageText'))->toHaveCount(1);
        $this->spyglassErrors = [];
    });

    it('marks each message once when a reader keeps SQLite from committing', function () {
        $file = tempnam(sys_get_temp_dir(), 'spyglass');
        config()->set('database.connections.'.app(Spyglass::class)->connectionName(), ['driver' => 'sqlite', 'database' => $file, 'busy_timeout' => 0, 'journal_mode' => 'delete']);
        DB::purge();

        try {
            (require __DIR__.'/../database/migrations/create_spyglass_tables.php')->up();
            (require __DIR__.'/../database/migrations/create_spyglass_alert_mutes_table.php')->up();
            $this->http->fake([...$this->telegram, 'chat.googleapis.com/*' => Factory::response([])]);
            AlertingModule::$results = ['api' => new Alert('Failed: api', 'Recovered: api'), 'web' => new Alert('Failed: web', 'Recovered: web')];
            monitor();
            AlertingModule::$results = ['api' => false, 'web' => false];
            monitorEveryMinute(5);
            $reader = new PDO("sqlite:{$file}");
            $first = null;
            DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($reader, &$first) {
                if (! str_starts_with($query, 'update') || ! str_contains(json_encode($bindings), 'closing\":[]') || DB::connection()->transactionLevel() === 0) {
                    return;
                }

                if ($first === null) {
                    $first = end($bindings);
                    $reader->beginTransaction();
                    $reader->query('select count(*) from spyglass_alerts')->fetchAll();
                } elseif (end($bindings) !== $first && $reader->inTransaction()) {
                    $reader->rollBack();
                }
            });

            monitor();
            $replies = fn () => array_values(array_filter(array_column(($this->sent)('chat.googleapis.com'), 'fallbackText'), fn (string $text) => str_contains($text, 'Recovered')));

            expect($first)->not->toBeNull()
                ->and($replies())->toBe(['[Shop] Recovered: web'])
                ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not update the resolved messages');

            monitorEveryMinute(2);

            expect($replies())->toBe(['[Shop] Recovered: web', '[Shop] Recovered: api']);
            $this->spyglassErrors = [];
        } finally {
            DB::purge();
            unlink($file);
        }
    })->skip(fn () => DB::connection()->getDriverName() !== 'sqlite', 'Only SQLite fails a commit because of a reader.');
});

describe('schedule severity', function () {
    it('keeps a failing task for the digest by default', function () {
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');

        monitor();

        expect(sentAlerts())->toBe([])
            ->and(alertRow('schedule.failing')->status)->toBe('failing')
            ->and(json_decode(alertRow('schedule.failing')->alert, true)['severity'])->toBe('digest');
    });

    it('alerts right away for a task marked immediate', function () {
        config()->set(moduleKey('schedule').'.tasks', ['backup:run' => ['immediate' => true]]);
        alertTask('backup:run');
        alertTask('report:send');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        alertRun('report:send', 'failed', '2026-03-01 03:00:00');

        monitor();

        expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: backup:run']);
    });

    it('reports a task as missed after its own missed_after', function () {
        config()->set(moduleKey('schedule').'.tasks', ['slow:run' => ['missed_after' => 600]]);

        foreach (['fast:run', 'slow:run'] as $label) {
            alertTask($label, expression: '* * * * *');
            alertRun($label, 'success', '2026-03-01 11:55:00');
        }

        expect(app(ScheduleQueries::class)->tasks()->pluck('missed', 'label')->all())->toBe(['fast:run' => true, 'slow:run' => false]);
    });
});

describe('mutes', function () {
    beforeEach(function () {
        Gate::define('viewSpyglass', fn ($user = null) => true);
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$grace = 1;
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();
    });

    it('sends nothing for a muted key until its mute expires, and still evaluates it', function () {
        $this->postJson('/spyglass/api/alerts/alerting.down/'.sha1('api').'/mute/24h')->assertNoContent();
        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe([])
            ->and(alertRow('alerting.down')->status)->toBe('failing');

        $this->travel(23)->hours();
        monitor();

        expect(sentAlerts())->toBe([]);

        $this->travel(1)->hours();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api'])
            ->and(DB::table(Mutes::TABLE)->count())->toBe(0);
    });

    it('mutes for 24 hours, 7 days or forever', function () {
        foreach (['24h' => '2026-03-02 12:00:00', '7d' => '2026-03-08 12:00:00', 'forever' => null] as $duration => $until) {
            $this->postJson('/spyglass/api/alerts/alerting.down/'.sha1('api')."/mute/{$duration}")->assertNoContent();

            $stored = DB::table(Mutes::TABLE)->value('until');

            expect($stored === null ? null : Date::parse($stored)->toDateTimeString())->toBe($until);
        }

        expect(DB::table(Mutes::TABLE)->count())->toBe(1);
    });

    it('names a muted key by its alert, also once the alert is gone', function () {
        $url = '/spyglass/api/alerts/alerting.down/'.sha1('api').'/mute/';
        $this->postJson($url.'forever')->assertNoContent();
        DB::table('spyglass_alerts')->delete();

        // Muted again without its alert: the title stays.
        $this->postJson($url.'7d')->assertNoContent();

        $muted = collect($this->getJson('/spyglass/api/alerts')->json('widgets'))->firstWhere('key', 'muted');

        expect($muted['rows'])->toHaveCount(1)
            ->and($muted['rows'][0]['subject'])->toBe('Deploy failed: api');
    });

    it('alerts for a key once it is unmuted', function () {
        $this->postJson('/spyglass/api/alerts/alerting.down/'.sha1('api').'/mute/forever')->assertNoContent();
        $this->travel(1)->minutes();
        monitor();

        expect(sentAlerts())->toBe([]);

        $this->postJson('/spyglass/api/alerts/alerting.down/'.sha1('api').'/unmute')->assertNoContent();
        $this->postJson('/spyglass/api/alerts/alerting.down/'.sha1('api').'/unmute')->assertNotFound();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Deploy failed: api']);
    });

    it('rejects a mute or an unmute without its CSRF token or without access', function () {
        $hash = sha1('api');
        // CSRF is not verified while running unit tests.
        $this->app['env'] = 'local';
        $this->post("/spyglass/api/alerts/alerting.down/{$hash}/mute/24h")->assertStatus(419);
        $this->post("/spyglass/api/alerts/alerting.down/{$hash}/unmute")->assertStatus(419);
        $this->app['env'] = 'testing';
        Gate::define('viewSpyglass', fn ($user = null) => false);
        $this->postJson("/spyglass/api/alerts/alerting.down/{$hash}/mute/24h")->assertForbidden();
        $this->postJson("/spyglass/api/alerts/alerting.down/{$hash}/unmute")->assertForbidden();

        expect(DB::table(Mutes::TABLE)->count())->toBe(0);
    });

    it('mutes only the key of an alert, for a known duration', function () {
        $this->postJson('/spyglass/api/alerts/alerting.down/'.sha1('web').'/mute/24h')->assertNotFound();
        $this->postJson('/spyglass/api/alerts/alerting.down/'.sha1('api').'/mute/1h')->assertNotFound();

        expect(DB::table(Mutes::TABLE)->count())->toBe(0);
    });
});

describe('digest', function () {
    it('mails the open alerts, the events of the last day, the resolved alerts and the muted keys, then forgets the resolved', function () {
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        config()->set(moduleKey('queue').'.alerts.failed_jobs', ['threshold' => 2]);
        alertFailedJob('1', 'App\Jobs\SendInvoice');
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api'), 'web' => new Alert('Deploy failed: web', 'Deploy recovered: web')];
        monitor();
        app(Mutes::class)->mute('alerting.down', 'api', null, 'Deploy failed: api');
        AlertingModule::$results['web'] = false;
        monitorEveryMinute(6);

        $this->artisan('spyglass:digest')->assertSuccessful();
        $digest = sentDigest();

        expect(digestLines($digest->open))->toBe(['Deploy failed: api (since Mar 1, 12:00 UTC, muted)', 'Scheduled task failed: backup:run (since Mar 1, 12:00 UTC)'])
            ->and($digest->counts)->toBe(['backup:run: 1 failed run', 'App\Jobs\SendInvoice: 1 failed job'])
            ->and(digestLines($digest->resolved))->toBe(['Deploy recovered: web (failed for <1s from Mar 1, 12:00 UTC)'])
            ->and($digest->muted)->toBe(1)
            ->and($digest->subject())->toBe('[Shop] Spyglass daily digest: 2 open, 1 resolved')
            ->and($digest->url())->toBe('http://localhost/spyglass/alerts')
            ->and(DB::table('spyglass_alerts')->pluck('status')->all())->toBe(['failing', 'failing']);
    });

    it('lists a key that recovered within its grace period, with how long it failed', function () {
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$grace = 5;
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitorEveryMinute(2);
        AlertingModule::$results = ['api' => false];
        monitor();

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentAlerts())->toBe([])
            ->and(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api (failed for ~2m from Mar 1, 12:00 UTC, not notified)']);
    });

    it('lists a key that recovered within its grace period after an unknown reading', function () {
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$grace = 5;
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitorEveryMinute(3);
        AlertingModule::$results = ['api' => null];
        monitorEveryMinute(1);
        AlertingModule::$results = ['api' => false];
        monitor();

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentAlerts())->toBe([])
            ->and(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api (failed for ~4m from Mar 1, 12:00 UTC, not notified)'])
            ->and(alertRow('alerting.down'))->toBeNull();
    });

    it('lists once a key that recovered many times within its grace period', function () {
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$grace = 5;

        foreach (range(1, 10) as $flap) {
            AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
            monitorEveryMinute(1);
            AlertingModule::$results = ['api' => false];
            monitorEveryMinute(1);
        }

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api (10 times, failed for ~10m in total, first from Mar 1, 12:00 UTC, not notified)'])
            ->and(alertRow('alerting.down'))->toBeNull();
    });

    it('is sent with a muted open alert alone, marked muted', function () {
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitor();
        app(Mutes::class)->mute('alerting.down', 'api', null, 'Deploy failed: api');

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(digestLines(sentDigest()->open))->toBe(['Deploy failed: api (since Mar 1, 12:00 UTC, muted)'])
            ->and(sentDigest()->counts)->toBe([])
            ->and(digestLines(sentDigest()->resolved))->toBe([]);
    });

    it('prints the start of a recovery in its timezone', function () {
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        config()->set('spyglass.alerts.digest.timezone', 'Europe/Rome');
        AlertingModule::$grace = 5;
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api')];
        monitorEveryMinute(2);
        AlertingModule::$results = ['api' => false];
        monitor();

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(digestLines(sentDigest()->resolved))->toBe(['Deploy recovered: api (failed for ~2m from Mar 1, 13:00 CET, not notified)']);
    });

    it('is skipped when there is nothing to report, even with muted keys', function () {
        app(Mutes::class)->mute('alerting.down', 'api', null, 'Deploy failed: api');

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentDigest())->toBeNull();
    });

    it('is skipped without a mail route', function () {
        config()->set('spyglass.alerts.channels', ['slack' => 'https://hooks.slack.test']);
        alertTask('backup:run');
        alertRun('backup:run', 'failed', '2026-03-01 03:00:00');
        monitor();

        $this->artisan('spyglass:digest')->assertSuccessful();

        expect(sentDigest())->toBeNull();
    });

    it('is scheduled once a day at its time and timezone, on one server', function () {
        $digest = fn (array $config) => array_values(array_filter(
            $this->bootApplication($config)->make(Schedule::class)->events(),
            fn (Event $event) => str_contains($event->command ?? '', 'spyglass:digest'),
        ));

        $events = $digest(['spyglass.schedule_monitor' => true]);

        expect($events)->toHaveCount(1)
            ->and($events[0]->expression)->toBe('0 8 * * *')
            ->and($events[0]->timezone)->toBe('UTC')
            ->and($events[0]->onOneServer)->toBeTrue()
            ->and($events[0]->evenInMaintenanceMode)->toBeTrue()
            ->and($events[0]->runInBackground)->toBeTrue();

        $events = $digest(['spyglass.schedule_monitor' => true, 'spyglass.alerts.digest' => ['at' => '07:30', 'timezone' => 'America/New_York']]);

        expect($events[0]->expression)->toBe('30 7 * * *')
            ->and($events[0]->timezone)->toBe('America/New_York')
            ->and($digest(['spyglass.schedule_monitor' => false]))->toBe([]);
    });
});

describe('alerts page', function () {
    beforeEach(function () {
        Gate::define('viewSpyglass', fn ($user = null) => true);
        config()->set('spyglass.modules.'.AlertingModule::class, ['enabled' => true]);
        AlertingModule::$results = ['api' => new Alert('Deploy failed: api', 'Deploy recovered: api', path: 'deploys/api'), 'web' => new Alert('Deploy failed: web', 'Deploy recovered: web')];
        monitor();
        AlertingModule::$results['web'] = false;
        monitorEveryMinute(6);
        app(Mutes::class)->mute('alerting.down', 'api', 168, 'Deploy failed: api');
    });

    it('lists the open alerts, the resolved ones and the muted keys, with their actions', function () {
        $widgets = collect($this->getJson('/spyglass/api/alerts')->assertOk()->json('widgets'))->keyBy('key');

        expect($widgets['open']['rows'])->toHaveCount(1)
            ->and($widgets['open']['rows'][0])->toMatchArray(['condition' => 'alerting.down', 'key_hash' => sha1('api'), 'severity' => 'immediate', 'muted' => true, 'link' => ['label' => 'Deploy failed: api', 'url' => 'deploys/api']])
            ->and(array_column($widgets['open']['actions'], 'url'))->toBe([
                'alerts/{condition}/{key_hash}/mute/24h',
                'alerts/{condition}/{key_hash}/mute/7d',
                'alerts/{condition}/{key_hash}/mute/forever',
            ])
            ->and($widgets['resolved']['rows'][0]['resolved_link']['label'])->toBe('Deploy recovered: web')
            ->and($widgets['muted']['rows'][0])->toMatchArray(['condition' => 'alerting.down', 'subject' => 'Deploy failed: api', 'until' => '2026-03-08T12:06:00.000Z'])
            ->and($widgets['muted']['actions'][0]['url'])->toBe('alerts/{condition}/{key_hash}/unmute');
    });

    it('reports the alerts for a coding agent', function () {
        $report = $this->getJson('/spyglass/api/alerts?format=agent')->assertOk()->json();

        expect($report['open'][0])->toMatchArray(['condition' => 'alerting.down', 'key' => 'api', 'key_hash' => sha1('api'), 'muted' => true])
            ->and($report['resolved'][0]['resolved'])->toBe('Deploy recovered: web')
            ->and($report['muted'][0])->toMatchArray(['key' => 'api', 'subject' => 'Deploy failed: api']);
    });

    it('lists a key cooling down after its alert, with the mute actions, and mutes it', function () {
        alertFailedJob('1', 'App\Jobs\SendInvoice');
        monitor();
        $this->travel(61)->minutes();
        monitorEveryMinute(6);
        $hash = sha1('App\Jobs\SendInvoice');

        $widgets = collect($this->getJson('/spyglass/api/alerts')->assertOk()->json('widgets'))->keyBy('key');
        $report = $this->getJson('/spyglass/api/alerts?format=agent')->assertOk()->json();

        expect(alertRow('queue.failed_jobs')->status)->toBe('closed')
            ->and($widgets['recently_alerted']['rows'])->toHaveCount(1)
            ->and($widgets['recently_alerted']['rows'][0])->toMatchArray(['condition' => 'queue.failed_jobs', 'key_hash' => $hash, 'muted' => false, 'notified_at' => '2026-03-01T12:06:00.000Z', 'cooldown_until' => '2026-03-02T12:06:00.000Z'])
            ->and(array_column($widgets['recently_alerted']['actions'], 'url'))->toContain('alerts/{condition}/{key_hash}/mute/forever')
            ->and(array_column($widgets['resolved']['actions'], 'url'))->toContain('alerts/{condition}/{key_hash}/mute/24h')
            ->and($report['recently_alerted'][0])->toMatchArray(['condition' => 'queue.failed_jobs', 'key' => 'App\Jobs\SendInvoice', 'key_hash' => $hash, 'subject' => 'Failed jobs: App\Jobs\SendInvoice']);

        $this->postJson("/spyglass/api/alerts/queue.failed_jobs/{$hash}/mute/forever")->assertNoContent();

        expect(collect($this->getJson('/spyglass/api/alerts')->json('widgets'))->keyBy('key')['recently_alerted']['rows'][0]['muted'])->toBeTrue();
    });

    it('shows the page without the mutes table', function () {
        $this->dropTable(Mutes::TABLE);

        $widgets = collect($this->getJson('/spyglass/api/alerts')->assertOk()->json('widgets'))->keyBy('key');

        expect($widgets['open']['rows'][0]['muted'])->toBeFalse()
            ->and($widgets['muted']['rows'])->toBe([])
            ->and($this->spyglassErrors[0]->message)->toStartWith('Spyglass could not read the muted alerts');
        $this->spyglassErrors = [];
    });

    it('is listed right after the overview', function () {
        expect($this->getJson('/spyglass/api')->json('modules.1'))->toBe(['key' => 'alerts', 'label' => 'Alerts']);
    });
});
