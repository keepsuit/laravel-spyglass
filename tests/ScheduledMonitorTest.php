<?php

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\AlertNotification;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Alerts\Monitor;
use Keepsuit\Spyglass\Alerts\Mutes;
use Keepsuit\Spyglass\Alerts\ScheduledMonitor;
use Keepsuit\Spyglass\Alerts\Severity;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Tests\Fixtures\AlertingModule;
use Keepsuit\Spyglass\Tests\Fixtures\WithScheduledMonitor;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process as SymfonyProcess;

uses(WithScheduledMonitor::class);

beforeEach(function () {
    Date::setTestNow('2026-03-01 12:00:00');
    Notification::fake();
    config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
    config()->set(moduleKey('schedule').'.alerts.failing', false);
    AlertingModule::$results = [];
    AlertingModule::$grace = 0;
    AlertingModule::$conditions = null;
    AlertingModule::$failure = null;

    /** @var list<array<string, int>> $processes the started keys given to each process */
    $this->processes = [];
    $this->starting = null;
    $this->app->singleton(ScheduledMonitor::class, fn ($app) => new class($app[Spyglass::class], $app[Heartbeats::class], $app[Monitor::class]) extends ScheduledMonitor
    {
        protected function startProcess(array $startedKeys): void
        {
            test()->processes = [...test()->processes, $startedKeys];
            value(test()->starting);
        }
    });
});

/**
 * One `schedule:run`, with the events Laravel leaves out in tests.
 *
 * @return list<array<string, int>> the started keys given to each process
 */
function schedulerMinute(): array
{
    test()->processes = [];
    event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
    test()->artisan('schedule:run')->assertSuccessful();
    event(new CommandFinished('schedule:run', new ArrayInput([]), new NullOutput, 0));

    return test()->processes;
}

/**
 * Runs `spyglass:monitor` as the process started by the scheduler does, with its environment.
 */
function runStarted(array $startedKeys): void
{
    $_SERVER['SPYGLASS_MONITOR_STARTED_KEYS'] = json_encode($startedKeys);

    try {
        test()->artisan('spyglass:monitor')->assertSuccessful();
    } finally {
        unset($_SERVER['SPYGLASS_MONITOR_STARTED_KEYS']);
    }
}

function sentCount(): int
{
    return collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])
        ->sum(fn (array $notifications) => count($notifications[AlertNotification::class] ?? []));
}

function failing(string ...$keys): array
{
    return array_combine($keys, array_map(fn (string $key) => new Alert("Deploy failed: {$key}", "Deploy recovered: {$key}"), $keys));
}

function storedAlerts(string $condition = 'alerting.down'): array
{
    return DB::table('spyglass_alerts')->where('condition', $condition)->pluck('status', 'key')->all();
}

it('starts one PHP process in a minute with nothing to send, and a second one to send an alert', function () {
    $database = tempnam(sys_get_temp_dir(), 'spyglass');
    $log = tempnam(sys_get_temp_dir(), 'spyglass');
    $artisan = fn (string ...$arguments) => (new SymfonyProcess([PHP_BINARY, __DIR__.'/Fixtures/artisan.php', ...$arguments], env: [
        'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'CACHE_STORE' => 'database', 'MAIL_MAILER' => 'array',
        'SPYGLASS_ALERTS_MAIL' => 'ops@example.com', 'PROCESS_LOG' => $log, 'APP_ENV' => 'production',
    ], timeout: 30))->mustRun();
    $processes = fn () => file($log, FILE_IGNORE_NEW_LINES);

    try {
        $paths = [Orchestra\Testbench\default_migration_path(), __DIR__.'/../database/migrations'];
        $artisan('migrate', '--force', '--realpath', ...array_map(fn (string $path) => "--path={$path}", $paths));
        config()->set('database.connections.process', ['driver' => 'sqlite', 'database' => $database, 'prefix' => '']);
        $db = DB::connection('process');

        file_put_contents($log, '');
        $artisan('schedule:run');
        // Long enough for a process started in the background to be logged.
        usleep(500_000);

        expect($processes())->toBe(['schedule:run'])
            ->and($db->table('spyglass_groups')->where('kind', 'heartbeat')->where('fingerprint', sha1('scheduler'))->value('last_seen_at'))->toStartWith('2026-03-01 12:00:30');

        $db->table('spyglass_queue_failed_jobs')->insert([
            'uuid' => 'a', 'connection' => 'database', 'queue' => 'default', 'job' => 'App\Jobs\Charge', 'attempts' => 1,
            'exception_class' => RuntimeException::class, 'fingerprint' => str_repeat('a', 40), 'failed_at' => '2026-03-01 12:00:00',
        ]);
        file_put_contents($log, '');
        $artisan('schedule:run');

        $notified = fn () => $db->table('spyglass_alerts')->where('condition', 'queue.failed_jobs')->value('notified');
        $deadline = microtime(true) + 15;

        while (! str_contains((string) $notified(), 'mail') && microtime(true) < $deadline) {
            usleep(50_000);
        }

        expect($notified())->toContain('mail')
            ->and($processes())->toBe(['schedule:run', 'spyglass:monitor {"queue.failed_jobs":1}']);
    } finally {
        DB::purge('process');
        @unlink($database);
        @unlink($log);
    }
});

it('records the heartbeat and starts no process when nothing fails', function () {
    expect(schedulerMinute())->toBe([])
        ->and(app(Heartbeats::class)->schedulerAge())->toBe(0)
        ->and(app(Heartbeats::class)->alertsAge())->toBe(0);
});

it('stores a new alert and leaves it to the started process, which sends it once', function () {
    AlertingModule::$results = failing('api');
    $started = schedulerMinute();

    expect($started)->toHaveCount(1)
        ->and(storedAlerts())->toBe(['api' => 'failing'])
        ->and(sentCount())->toBe(0);

    runStarted($started[0]);

    expect(sentCount())->toBe(1);

    $this->travel(5)->minutes();

    expect(schedulerMinute())->toBe([])->and(sentCount())->toBe(1);
});

it('leaves a reminder to the started process', function () {
    config()->set('spyglass.alerts.remind_after', 1);
    AlertingModule::$results = failing('api');
    runStarted(schedulerMinute()[0]);

    $this->travel(60)->minutes();
    $started = schedulerMinute();

    expect($started)->toHaveCount(1)->and(sentCount())->toBe(1);

    runStarted($started[0]);

    expect(sentCount())->toBe(2);
});

it('leaves the resolved messages of a live channel to the started process', function () {
    $http = app('spyglass.http')->preventStrayRequests();
    $http->fake(['*' => $http->response(['ok' => true, 'result' => ['message_id' => 7]])]);
    config()->set('spyglass.alerts.channels', ['telegram' => ['token' => '1:secret', 'chat' => '-100']]);
    AlertingModule::$results = failing('api');
    runStarted(schedulerMinute()[0]);
    AlertingModule::$results = ['api' => false];

    foreach (range(1, 2) as $run) {
        $this->travel(5)->minutes();
        $started = schedulerMinute();
    }

    expect($started)->toHaveCount(1);
    $http->assertSentCount(1);

    runStarted($started[0]);

    $http->assertSentCount(2);
    $this->travel(5)->minutes();

    expect(schedulerMinute())->toBe([]);
});

it('keeps the resolved messages when the database refuses writes before the started process', function () {
    $http = app('spyglass.http')->preventStrayRequests();
    $http->fake(['*' => $http->response(['ok' => true, 'result' => ['message_id' => 7]])]);
    config()->set('spyglass.alerts.channels', ['telegram' => ['token' => '1:secret', 'chat' => '-100']]);
    AlertingModule::$results = failing('api');
    runStarted(schedulerMinute()[0]);
    AlertingModule::$results = ['api' => false];
    $this->travel(5)->minutes();
    schedulerMinute();
    $this->travel(5)->minutes();

    $refusing = true;
    $closed = false;
    app(Spyglass::class)->connection()->beforeExecuting(function (string $query, array $bindings) use (&$refusing, &$closed) {
        if (! $refusing || ! str_starts_with($query, 'update') || ! str_contains($query, 'spyglass_alerts')) {
            return;
        }

        // The evaluation closes the alert first, then every write that follows fails but the one clearing the messages.
        $clears = str_contains(json_encode($bindings), '\\"closing\\":[]');
        throw_if($closed && ! $clears, new RuntimeException('Lock timeout'));
        $closed = true;
    });
    $started = schedulerMinute();
    $refusing = false;
    $this->spyglassErrors = [];
    runStarted($started[0]);

    $http->assertSentCount(2);
});

it('starts no process for resolved messages of a channel no longer configured', function () {
    $http = app('spyglass.http')->preventStrayRequests();
    $http->fake(['*' => $http->response(['ok' => true, 'result' => ['message_id' => 7]])]);
    config()->set('spyglass.alerts.channels', ['telegram' => ['token' => '1:secret', 'chat' => '-100']]);
    AlertingModule::$results = failing('api');
    runStarted(schedulerMinute()[0]);
    config()->set('spyglass.alerts.channels', ['mail' => 'ops@example.com']);
    AlertingModule::$results = ['api' => false];

    foreach (range(1, 3) as $run) {
        $this->travel(5)->minutes();

        expect(schedulerMinute())->toBe([]);
    }
});

it('starts no process for a muted alert or one for the digest', function () {
    app(Mutes::class)->mute('alerting.down', 'api', null, 'Deploy failed: api');
    AlertingModule::$conditions = [
        new Condition('down', fn () => failing('api')),
        new Condition('slow', fn () => failing('web'), severity: Severity::Digest),
    ];

    expect(schedulerMinute())->toBe([])
        ->and(storedAlerts())->toBe(['api' => 'failing'])
        ->and(storedAlerts('alerting.slow'))->toBe(['web' => 'failing']);
});

it('evaluates after the other due tasks, only when the monitor is due', function () {
    $order = [];
    app(Schedule::class)->call(function () use (&$order) {
        $order[] = 'task';
    })->everyMinute();
    AlertingModule::$results = function () use (&$order) {
        $order[] = 'evaluation';

        return [];
    };
    schedulerMinute();

    expect($order)->toBe(['task', 'evaluation']);

    $this->travel(1)->minutes();
    schedulerMinute();

    expect($order)->toBe(['task', 'evaluation', 'task']);
});

it('runs the other tasks and evaluates the alerts when the heartbeat fails', function () {
    $ran = false;
    app(Schedule::class)->call(function () use (&$ran) {
        $ran = true;
    })->everyMinute();
    AlertingModule::$results = failing('api');
    app(Spyglass::class)->connection()->beforeExecuting(function (string $query, array $bindings) {
        throw_if(in_array(sha1('scheduler'), $bindings, true) && str_starts_with($query, 'insert'), new RuntimeException('Lock timeout'));
    });

    expect(schedulerMinute())->toHaveCount(1)
        ->and($ran)->toBeTrue()
        ->and(storedAlerts())->toBe(['api' => 'failing'])
        ->and(array_map(fn ($error) => $error->message, $this->spyglassErrors))->toBe(['Spyglass could not record the scheduler heartbeat: Lock timeout']);

    $this->spyglassErrors = [];
});

it('records the heartbeat when the evaluation fails', function () {
    AlertingModule::$results = fn () => throw new RuntimeException('Redis down');

    expect(schedulerMinute())->toBe([])
        ->and(app(Heartbeats::class)->schedulerAge())->toBe(0)
        ->and($this->spyglassErrors)->toHaveCount(1);

    $this->spyglassErrors = [];
});

it('reports a process that cannot be started', function () {
    AlertingModule::$results = failing('api');
    $this->starting = fn () => throw new RuntimeException('Cannot fork');
    schedulerMinute();

    expect($this->spyglassErrors)->toHaveCount(1);

    $this->spyglassErrors = [];
});

it('leaves the conditions past its time budget to the started process, with their grace period and settling', function () {
    $slow = false;
    $web = failing('web');
    AlertingModule::$conditions = [
        new Condition('down', function () use (&$slow) {
            if ($slow) {
                Date::setTestNow(Date::now()->addSeconds(11));
            }

            return [];
        }),
        new Condition('pending', fn () => failing('api'), grace: 10),
        new Condition('settling', function () use (&$web) {
            return $web;
        }),
    ];
    runStarted(schedulerMinute()[0]);
    $web = ['web' => false];
    $this->travel(5)->minutes();

    expect(schedulerMinute())->toBe([]);

    $before = DB::table('spyglass_alerts')->orderBy('id')->get()->all();
    $slow = true;
    $this->travel(5)->minutes();
    $started = schedulerMinute();

    expect($started)->toHaveCount(1)
        ->and(DB::table('spyglass_alerts')->orderBy('id')->get()->all())->toEqual($before);

    $slow = false;
    runStarted($started[0]);

    expect(storedAlerts('alerting.pending'))->toBe(['api' => 'failing'])
        ->and(storedAlerts('alerting.settling'))->toBe(['web' => 'closed'])
        ->and(sentCount())->toBe(2);
});

it('only records the heartbeat while another run holds the lock', function () {
    AlertingModule::$results = failing('api');
    $lock = app(Spyglass::class)->cache()->getStore()->lock('spyglass:monitor', 600);
    $lock->get();

    expect(schedulerMinute())->toBe([])
        ->and(app(Heartbeats::class)->schedulerAge())->toBe(0)
        ->and(storedAlerts())->toBe([]);

    $lock->release();
});

it('releases the lock before it starts the process', function () {
    AlertingModule::$results = failing('api');
    $free = null;
    $this->starting = function () use (&$free) {
        $lock = app(Spyglass::class)->cache()->getStore()->lock('spyglass:monitor', 600);
        $free = $lock->get();
        $lock->release();
    };
    schedulerMinute();

    expect($free)->toBeTrue();
});

it('starts at most 100 alerts of a condition in a minute, and the rest on the next one', function () {
    AlertingModule::$results = failing(...array_map(fn (int $i) => "app-{$i}", range(1, 150)));
    runStarted(schedulerMinute()[0]);

    expect(storedAlerts())->toHaveCount(100)->and(sentCount())->toBe(100);

    $this->travel(5)->minutes();
    runStarted(schedulerMinute()[0]);

    expect(storedAlerts())->toHaveCount(150)->and(sentCount())->toBe(150);
});

it('evaluates the alerts in maintenance mode', function () {
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    AlertingModule::$results = failing('api');
    $this->app->maintenanceMode()->activate([]);

    try {
        expect(schedulerMinute())->toHaveCount(1)
            ->and(app(Heartbeats::class)->schedulerAge())->toBe(0);
    } finally {
        $this->app->maintenanceMode()->deactivate();
    }
});

it('is listed on the Schedule page by its name', function () {
    schedulerMinute();

    $task = DB::table('spyglass_schedule_tasks')->where('label', 'spyglass:monitor')->first();

    expect($task->type)->toBe('closure')
        ->and(array_filter(app(Schedule::class)->events(), fn (Event $event) => $event->description === 'spyglass:monitor'))->toHaveCount(1);
});

it('evaluates the alerts when a command of the application calls schedule:run', function () {
    AlertingModule::$results = failing('api');
    // Without `CommandFinished`, as `$this->call('schedule:run')` in a command.
    $this->artisan('schedule:run')->assertSuccessful();
    $this->app->terminate();

    expect($this->processes)->toHaveCount(1)->and(storedAlerts())->toBe(['api' => 'failing']);
});

it('evaluates the alerts of the previous run when a command calls schedule:run in a loop', function () {
    AlertingModule::$results = failing('api');
    $this->artisan('schedule:run')->assertSuccessful();

    expect($this->processes)->toBe([]);

    $this->travel(5)->minutes();
    $this->artisan('schedule:run')->assertSuccessful();

    expect($this->processes)->toHaveCount(1);
});
