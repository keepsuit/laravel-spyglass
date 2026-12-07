<?php

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\AlertNotification;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Tests\Fixtures\QueueJob;
use Keepsuit\Spyglass\Tests\Fixtures\WithAllModules;

uses(WithAllModules::class);

beforeEach(function () {
    $this->enableModule($this->app, QueueModule::class);
    $this->enableModule($this->app, HealthModule::class);
    // Health checks are tested on their own: here only the ones a test breaks.
    config()->set('spyglass.alerts.conditions.health', false);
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

function monitor(): void
{
    test()->artisan('spyglass:monitor')->assertSuccessful();
}

describe('exceptions', function () {
    it('alerts once for a new exception group and again when it is reopened after being resolved', function () {
        seedExceptionGroup(str_repeat('a', 40), ['first_seen_at' => '2026-03-01 11:59:00', 'last_seen_at' => '2026-03-01 11:59:00']);

        monitor();
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);

        DB::table('spyglass_groups')->where('signature', str_repeat('a', 40))->update(['resolved_at' => '2026-03-01 12:00:00']);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException']);

        DB::table('spyglass_groups')->where('signature', str_repeat('a', 40))->update(['last_seen_at' => '2026-03-01 12:00:01']);
        monitor();

        expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException', '[Shop] Reopened exception: RuntimeException']);
    });
});

it('alerts only for exception groups seen within the last hour, so the first run does not send the whole backlog', function () {
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 10:59:59']);

    monitor();

    expect(sentAlerts())->toBe([]);
});

it('alerts for a failing scheduled task and when it recovers', function () {
    DB::table(ScheduleModule::TASKS)->insert([
        'key' => sha1('backup'), 'label' => 'backup:run', 'type' => 'command', 'command' => 'php artisan backup:run',
        'schedules' => json_encode([['expression' => '0 3 * * *', 'timezone' => 'UTC']]),
        'first_seen_at' => '2026-01-01 00:00:00', 'last_seen_at' => '2026-03-01 12:00:00',
    ]);
    $run = fn (string $status, string $at) => DB::table(ScheduleModule::RUNS)->insert(['id' => (string) Str::ulid(), 'task' => sha1('backup'), 'started_at' => $at, 'status' => $status, 'exit_code' => $status === 'failed' ? 1 : 0, 'host' => 'web-1']);

    $run('failed', '2026-03-01 03:00:00');
    monitor();
    monitor();
    $run('success', '2026-03-01 11:59:00');
    monitor();

    expect(sentAlerts())->toBe(['[Shop] Scheduled task failed: backup:run', '[Shop] Scheduled task recovered: backup:run']);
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
        $stuck = true;
        $heartbeats = Mockery::mock(Heartbeats::class, [app(Spyglass::class)])->makePartial();
        $heartbeats->shouldReceive('queues')->andReturnUsing(function () use (&$stuck) {
            return [['connection' => 'database', 'queue' => 'default', 'pending' => 1, 'oldest_pending_seconds' => $stuck ? 120 : null, 'stuck_after_seconds' => 60, 'stuck' => $stuck]];
        });
        $this->app->instance(Heartbeats::class, $heartbeats);

        monitor();
        $stuck = null;
        monitor();
        $stuck = true;
        monitor();

        expect(sentAlerts())->toBe([]);

        monitor();
        $stuck = null;
        monitor();

        expect(sentAlerts())->toBe(['[Shop] Queue stuck: database / default']);
    });
});

it('alerts for a health check in error and when it recovers', function () {
    config()->set('spyglass.alerts.conditions.health', true);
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

it('alerts per job class with failed jobs in the last hour, once enabled', function () {
    $fail = fn (string $uuid, string $job) => DB::table(QueueModule::FAILED_JOBS)->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'job' => $job, 'attempts' => 1,
        'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'failed_at' => Date::now('UTC')->toDateTimeString(),
    ]);
    $fail('1', 'App\Jobs\SendInvoice');

    monitor();

    expect(sentAlerts())->toBe([]);

    config()->set('spyglass.alerts.conditions.failed_jobs', true);
    monitor();
    $fail('2', 'App\Jobs\SendInvoice');
    $fail('3', 'App\Jobs\SyncStock');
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

it('alerts for log messages at critical and above, once enabled', function () {
    config()->set('spyglass.alerts.conditions.logs', true);
    $log = fn (string $level, string $message) => DB::table('spyglass_entries')->insert([
        'kind' => 'log', 'signature' => sha1($level.$message), 'level' => $level, 'message' => $message, 'recorded_at' => Date::now('UTC')->format('Y-m-d H:i:s.v'),
    ]);
    $log('error', 'Payment declined');
    $log('critical', 'Payment gateway down');

    monitor();
    $this->travel(61)->minutes();
    monitor();

    expect(sentAlerts())->toBe(['[Shop] Critical log: Payment gateway down', '[Shop] Critical log quiet for 60 minutes: Payment gateway down']);
});

it('reminds every remind_after hours while still failing', function () {
    config()->set('spyglass.alerts.remind_after', 2);
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 11:59:00']);

    monitor();
    $this->travel(119)->minutes();
    monitor();
    $this->travel(1)->minutes();
    monitor();
    monitor();

    expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException', '[Shop] Still failing: New exception: RuntimeException']);
});

it('alerts for a new exception group even behind 100 already alerted', function () {
    foreach (range(1, 100) as $i) {
        seedExceptionGroup(sha1((string) $i), ['last_seen_at' => '2026-03-01 11:59:00']);
    }

    monitor();
    seedExceptionGroup(str_repeat('a', 40), ['class' => LogicException::class, 'last_seen_at' => '2026-03-01 11:58:00']);
    monitor();

    expect(sentAlerts())->toHaveCount(101)->toContain('[Shop] New exception: LogicException');
});

it('sends no reminder with remind_after at 0', function () {
    config()->set('spyglass.alerts.remind_after', 0);
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 11:59:00']);

    monitor();
    $this->travel(1)->minutes();
    monitor();

    expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException']);
});

it('retries a recovery that could not be sent, and resolves silently a failure nobody was told of', function () {
    $pager = new ArrayObject(['broken' => false, 'sent' => []]);
    Notification::swap($manager = new ChannelManager(app()));
    $manager->extend('pager', fn () => new class($pager)
    {
        public function __construct(public ArrayObject $pager) {}

        public function send(object $notifiable, AlertNotification $notification): void
        {
            throw_if($this->pager['broken'], new RuntimeException('Pager down'));
            $this->pager['sent'] = [...$this->pager['sent'], $notification->subject()];
        }
    });
    config()->set('spyglass.alerts.channels', ['pager' => 'ops']);
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 11:59:00']);

    monitor();
    $pager['broken'] = true;
    DB::table('spyglass_groups')->where('signature', str_repeat('a', 40))->update(['resolved_at' => '2026-03-01 12:00:00']);
    monitor();

    expect(DB::table('spyglass_alerts')->value('status'))->toBe('resolved');
    $this->spyglassErrors = [];

    $pager['broken'] = false;
    monitor();

    expect($pager['sent'])->toBe(['[Shop] New exception: RuntimeException', '[Shop] Exception resolved: RuntimeException'])
        ->and(DB::table('spyglass_alerts')->count())->toBe(0);

    $pager['broken'] = true;
    seedExceptionGroup(str_repeat('b', 40), ['last_seen_at' => '2026-03-01 11:59:00']);
    monitor();
    DB::table('spyglass_groups')->where('signature', str_repeat('b', 40))->update(['resolved_at' => '2026-03-01 12:00:00']);
    $pager['broken'] = false;
    monitor();

    expect($pager['sent'])->toHaveCount(2)
        ->and(DB::table('spyglass_alerts')->count())->toBe(0);
    $this->spyglassErrors = [];
});

it('evaluates nothing without a channel route, and still records the heartbeat', function () {
    config()->set('spyglass.alerts.channels', ['mail' => null, 'slack' => '']);
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 11:59:00']);

    monitor();

    expect(Notification::sentNotifications())->toBe([])
        ->and(DB::table('spyglass_alerts')->count())->toBe(0)
        ->and(app(Heartbeats::class)->schedulerAge())->toBe(0);
});

it('skips a condition turned off', function () {
    config()->set('spyglass.alerts.conditions.exceptions', false);
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 11:59:00']);

    monitor();

    expect(sentAlerts())->toBe([]);
});

it('keeps evaluating the other conditions when one fails', function () {
    $this->app->instance(ScheduleQueries::class, Mockery::mock(ScheduleQueries::class)->shouldReceive('tasks')->andThrow(new RuntimeException('Schedule down'))->getMock());
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 11:59:00']);

    monitor();

    expect(sentAlerts())->toBe(['[Shop] New exception: RuntimeException'])
        ->and($this->spyglassErrors)->toHaveCount(1)
        ->and($this->spyglassErrors[0]->message)->toContain('schedule');
    $this->spyglassErrors = [];
});

it('sends on every channel even when one throws, and retries only that one', function () {
    $sent = new ArrayObject;
    $pager = new ArrayObject(['broken' => true]);
    Notification::swap($manager = new ChannelManager(app()));
    $manager->extend('chat', fn () => new class($sent)
    {
        public function __construct(public ArrayObject $sent) {}

        public function send(object $notifiable, AlertNotification $notification): void
        {
            $this->sent[] = $notification->subject();
        }
    });
    $manager->extend('pager', fn () => new class($pager)
    {
        public function __construct(public ArrayObject $pager) {}

        public function send(object $notifiable, AlertNotification $notification): void
        {
            throw_if($this->pager['broken'], new RuntimeException('Pager down'));
            $this->pager['sent'] = true;
        }
    });
    config()->set('spyglass.alerts.channels', ['pager' => 'ops', 'chat' => 'ops']);
    seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 11:59:00']);

    monitor();

    expect($sent->getArrayCopy())->toBe(['[Shop] New exception: RuntimeException'])
        ->and(json_decode(DB::table('spyglass_alerts')->value('notified'), true))->toHaveKeys(['chat'])->not->toHaveKey('pager')
        ->and($this->spyglassErrors)->toHaveCount(1)
        ->and($this->spyglassErrors[0]->message)->toContain('[pager]');
    $this->spyglassErrors = [];

    $pager['broken'] = false;
    $this->travel(1)->minutes();
    monitor();

    expect($sent->getArrayCopy())->toBe(['[Shop] New exception: RuntimeException'])
        ->and($pager['sent'] ?? false)->toBeTrue()
        ->and(json_decode(DB::table('spyglass_alerts')->value('notified'), true))->toHaveKeys(['pager', 'chat']);
});

describe('content', function () {
    function exceptionAlert(string $state = 'failing'): AlertNotification
    {
        return new AlertNotification([
            'subject' => 'New exception: RuntimeException',
            'resolved' => 'Exception resolved: RuntimeException',
            'lines' => ['Boom', 'Location: app/Foo.php:1'],
            'path' => 'exceptions/'.str_repeat('a', 40),
            'prompt' => 'exceptions/'.str_repeat('a', 40).'?format=agent-markdown',
        ], $state);
    }

    it('links the mail to the dashboard page and its report for a coding agent', function () {
        $mail = exceptionAlert()->toMail(new AnonymousNotifiable);

        expect($mail->subject)->toBe('[Shop] New exception: RuntimeException')
            ->and($mail->level)->toBe('error')
            ->and($mail->introLines)->toBe(['Boom', 'Location: app/Foo.php:1', 'Report for a coding agent: http://localhost/spyglass/api/exceptions/'.str_repeat('a', 40).'?format=agent-markdown'])
            ->and($mail->actionUrl)->toBe('http://localhost/spyglass/exceptions/'.str_repeat('a', 40));
    });

    it('drops the details and the report from a recovery', function () {
        $mail = exceptionAlert('resolved')->toMail(new AnonymousNotifiable);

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
        seedExceptionGroup(str_repeat('a', 40), ['last_seen_at' => '2026-03-01 11:59:00'], ['tenant:acme']);
        DB::table('spyglass_entries')->update(['body' => json_encode([['file' => 'app/Secret.php']]), 'context' => json_encode(['token' => 'secret'])]);

        monitor();

        Notification::assertSentOnDemand(AlertNotification::class, function (AlertNotification $notification) {
            $sent = json_encode([$notification->toArray(new AnonymousNotifiable), $notification->toMail(new AnonymousNotifiable)->toArray()]);

            return str_contains($sent, 'Boom') && ! str_contains($sent, 'Secret') && ! str_contains($sent, 'secret');
        });
    });
});
