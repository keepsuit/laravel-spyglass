<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Tests\Fixtures\QueueJob;
use Keepsuit\Spyglass\Tests\Fixtures\WithQueueModule;

uses(WithQueueModule::class);

function heartbeats(): Heartbeats
{
    return app(Heartbeats::class);
}

it('has no scheduler heartbeat before spyglass:monitor runs', function () {
    expect(heartbeats()->schedulerAge())->toBeNull();
});

it('records the scheduler heartbeat when spyglass:monitor runs', function () {
    $this->freezeSecond();
    $this->artisan('spyglass:monitor')->assertSuccessful();

    expect(heartbeats()->schedulerAge())->toBe(0);

    $this->travel(90)->seconds();

    expect(heartbeats()->schedulerAge())->toBe(90);

    $this->artisan('spyglass:monitor')->assertSuccessful();

    expect(heartbeats()->schedulerAge())->toBe(0);
});

function monitorEvents(Application $app): array
{
    return array_values(array_filter($app->make(Schedule::class)->events(), fn (Event $event) => $event->description === 'spyglass:monitor'));
}

it('schedules spyglass:monitor every minute in the process of the scheduler, even in maintenance mode', function () {
    $events = monitorEvents($this->bootApplication(['spyglass.schedule_monitor' => true]));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('* * * * *')
        ->and($events[0]->evenInMaintenanceMode)->toBeTrue()
        ->and($events[0]->runInBackground)->toBeFalse();
});

it('schedules spyglass:monitor at the interval set', function (int|string $minutes, string $expression) {
    expect(monitorEvents($this->bootApplication(['spyglass.schedule_monitor' => $minutes]))[0]->expression)->toBe($expression);
})->with([
    [1, '* * * * *'],
    ['5', '*/5 * * * *'],
    [90, '*/30 * * * *'],
]);

it('can disable the monitor schedule', function () {
    expect(monitorEvents($this->bootApplication(['spyglass.schedule_monitor' => false])))->toBeEmpty();
});

function heartbeatQueue(string $connection, string $queue, ?string $bucket = null): void
{
    insertQueueAggregates(['bucket' => $bucket ?? now()->toDateTimeString(), 'connection' => $connection, 'queue' => $queue, 'job' => 'A', 'queued' => 1]);
}

it('reads the age of the oldest pending job of each queue against its threshold', function () {
    $this->freezeSecond();
    config()->set(moduleKey('queue').'.stuck_after', ['*' => 600, 'database:emails' => 60]);
    heartbeatQueue('database', 'default');
    heartbeatQueue('database', 'emails');
    heartbeatQueue('database', 'empty');
    Queue::connection('database')->push(new QueueJob);
    Queue::connection('database')->push(new QueueJob, queue: 'emails');
    Queue::connection('database')->later(3600, new QueueJob, queue: 'empty');

    $this->travel(5)->minutes();

    expect(app(QueueQueries::class)->heartbeats())->toBe([
        ['connection' => 'database', 'queue' => 'default', 'pending' => 1, 'oldest_pending_seconds' => 300, 'stuck_after_seconds' => 600, 'stuck' => false],
        ['connection' => 'database', 'queue' => 'emails', 'pending' => 1, 'oldest_pending_seconds' => 300, 'stuck_after_seconds' => 60, 'stuck' => true],
        ['connection' => 'database', 'queue' => 'empty', 'pending' => 0, 'oldest_pending_seconds' => 0, 'stuck_after_seconds' => 600, 'stuck' => false],
    ]);

    $this->travel(6)->minutes();

    expect(app(QueueQueries::class)->heartbeats()[0])->toMatchArray(['oldest_pending_seconds' => 660, 'stuck' => true]);
});

it('leaves the oldest pending job age unavailable when the driver cannot report it', function () {
    config()->set('queue.connections.broken', ['driver' => 'missing']);
    heartbeatQueue('sync', 'default');
    heartbeatQueue('broken', 'default');

    expect(app(QueueQueries::class)->heartbeats())->toBe([
        ['connection' => 'broken', 'queue' => 'default', 'pending' => null, 'oldest_pending_seconds' => null, 'stuck_after_seconds' => 600, 'stuck' => null],
        ['connection' => 'database', 'queue' => 'default', 'pending' => 0, 'oldest_pending_seconds' => 0, 'stuck_after_seconds' => 600, 'stuck' => false],
        ['connection' => 'sync', 'queue' => 'default', 'pending' => 0, 'oldest_pending_seconds' => null, 'stuck_after_seconds' => 600, 'stuck' => null],
    ]);
});

it('leaves the age unavailable when a pending job carries no creation time', function () {
    config()->set('queue.connections.headless', ['driver' => 'redis']);
    Queue::extend('redis', fn () => new class implements ConnectorInterface
    {
        public function connect(array $config)
        {
            return new class(DB::connection(), 'jobs') extends DatabaseQueue
            {
                public function creationTimeOfOldestPendingJob($queue = null)
                {
                    return null;
                }
            };
        }
    });
    heartbeatQueue('headless', 'default');
    heartbeatQueue('headless', 'empty');
    Queue::connection('database')->push(new QueueJob);

    expect(collect(app(QueueQueries::class)->heartbeats())->where('connection', 'headless')->values()->all())->toBe([
        ['connection' => 'headless', 'queue' => 'default', 'pending' => 1, 'oldest_pending_seconds' => null, 'stuck_after_seconds' => 600, 'stuck' => null],
        ['connection' => 'headless', 'queue' => 'empty', 'pending' => 0, 'oldest_pending_seconds' => 0, 'stuck_after_seconds' => 600, 'stuck' => false],
    ]);
});

it('reads the age through the first connection of a failover connection', function () {
    $this->freezeSecond();
    config()->set('queue.connections.failover', ['driver' => 'failover', 'connections' => ['database', 'sync']]);
    heartbeatQueue('failover', 'default');
    Queue::connection('database')->push(new QueueJob);

    $this->travel(2)->minutes();

    expect(collect(app(QueueQueries::class)->heartbeats())->firstWhere('connection', 'failover'))->toMatchArray(['oldest_pending_seconds' => 120, 'stuck' => false]);
});

it('always checks the default queue of the default connection, even never dispatched to', function () {
    $this->freezeSecond();
    Queue::connection('database')->push(new QueueJob);

    $this->travel(11)->minutes();

    expect(app(QueueQueries::class)->heartbeats())->toBe([
        ['connection' => 'database', 'queue' => 'default', 'pending' => 1, 'oldest_pending_seconds' => 660, 'stuck_after_seconds' => 600, 'stuck' => true],
    ]);
});

it('checks the default queue of the connections behind a default failover connection', function (bool $dispatched) {
    $this->freezeSecond();
    config()->set(['queue.default' => 'failover', 'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['database', 'sync']]]);

    if ($dispatched) {
        heartbeatQueue('database', 'default');
    }

    Queue::connection('database')->push(new QueueJob);

    $this->travel(11)->minutes();

    Artisan::call('spyglass:status', ['--json' => true]);
    $queue = json_decode(Artisan::output(), true)['modules']['queue'];

    expect($queue['queues'])->toBe([
        ['connection' => 'database', 'queue' => 'default', 'pending' => 1, 'oldest_pending_seconds' => 660, 'stuck_after_seconds' => 600, 'stuck' => true],
    ])->and($queue['count'])->toBe(1);
})->with(['never dispatched' => false, 'dispatch recorded' => true]);

it('checks the default queue of every connection behind a default failover connection', function () {
    $this->freezeSecond();
    config()->set(['queue.default' => 'failover', 'queue.connections.broken' => ['driver' => 'missing'], 'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['broken', 'database']]]);
    Queue::connection('database')->push(new QueueJob);

    $this->travel(11)->minutes();

    expect(collect(app(QueueQueries::class)->heartbeats())->firstWhere('connection', 'database'))->toMatchArray(['oldest_pending_seconds' => 660, 'stuck' => true]);
});

it('reads the threshold of a queue behind a failover connection by backend, then failover alias, then wildcard', function (array $thresholds, int $expected, bool $nested = false) {
    $this->freezeSecond();
    config()->set(['queue.default' => 'failover', 'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['database', 'sync']]]);

    if ($nested) {
        config()->set(['queue.default' => 'outer', 'queue.connections.outer' => ['driver' => 'failover', 'connections' => ['failover']]]);
    }

    config()->set(moduleKey('queue').'.stuck_after', $thresholds);

    expect(collect(app(QueueQueries::class)->heartbeats())->firstWhere('connection', 'database')['stuck_after_seconds'])->toBe($expected);
})->with([
    'backend' => [['*' => 300, 'failover:default' => 120, 'database:default' => 60], 60],
    'failover alias' => [['*' => 300, 'failover:default' => 120], 120],
    'wildcard' => [['*' => 300], 300],
    'nested failover alias' => [['*' => 300, 'outer:default' => 120], 120, true],
]);

it('checks every queue, past the cap of the queue page', function () {
    foreach (range(1, 21) as $i) {
        heartbeatQueue('database', sprintf('q%02d', $i));
    }

    expect(array_column(app(QueueQueries::class)->heartbeats(), 'queue'))->toHaveCount(22)->toContain('q21')
        ->and(app(QueueQueries::class)->sizes(now()->subDay()))->toHaveCount(20);
});

it('checks the queues seen within the counters retention', function () {
    heartbeatQueue('database', 'recent', now()->subDays(6)->toDateTimeString());
    heartbeatQueue('database', 'old', now()->subDays(8)->toDateTimeString());

    expect(array_column(app(QueueQueries::class)->heartbeats(), 'queue'))->toBe(['default', 'recent']);
});

it('has no queues to check when the queue module is disabled', function () {
    heartbeatQueue('database', 'default');
    config()->set(moduleKey('queue').'.enabled', false);

    expect(app(QueueQueries::class)->heartbeats())->toBe([]);
});

it('shows the oldest pending job age of each queue in spyglass:status, and counts the stuck ones', function () {
    $this->freezeSecond();
    heartbeatQueue('database', 'default');
    heartbeatQueue('database', 'emails');
    Queue::connection('database')->push(new QueueJob);

    $this->travel(11)->minutes();

    Artisan::call('spyglass:status', ['--json' => true]);
    $queue = json_decode(Artisan::output(), true)['modules']['queue'];

    expect($queue['summary'])->toBe('0 failed jobs, 1 stuck queues')
        ->and($queue['count'])->toBe(1)
        ->and($queue['queues'])->toBe([
            ['connection' => 'database', 'queue' => 'default', 'pending' => 1, 'oldest_pending_seconds' => 660, 'stuck_after_seconds' => 600, 'stuck' => true],
            ['connection' => 'database', 'queue' => 'emails', 'pending' => 0, 'oldest_pending_seconds' => 0, 'stuck_after_seconds' => 600, 'stuck' => false],
        ]);

    Artisan::call('spyglass:status');

    expect(Artisan::output())->toContain('- connection: `database` · queue: `default` · pending: 1 · oldest_pending_seconds: 660 · stuck_after_seconds: 600 · stuck: yes');
});

it('shows an unavailable age as such in the Markdown status, and as null in JSON', function () {
    heartbeatQueue('sync', 'default');

    Artisan::call('spyglass:status', ['--json' => true]);

    expect(collect(json_decode(Artisan::output(), true)['modules']['queue']['queues'])->firstWhere('connection', 'sync'))
        ->toMatchArray(['oldest_pending_seconds' => null, 'stuck' => null]);

    Artisan::call('spyglass:status');

    expect(Artisan::output())->toContain('- connection: `sync` · queue: `default` · pending: 0 · oldest_pending_seconds: unavailable · stuck_after_seconds: 600 · stuck: unavailable');
});

it('shows the oldest pending job age of each queue on the queue page', function () {
    Gate::define('viewSpyglass', fn ($user = null) => true);
    $this->freezeSecond();
    heartbeatQueue('database', 'default');
    heartbeatQueue('database', 'emails');
    heartbeatQueue('sync', 'default');
    Queue::connection('database')->push(new QueueJob);

    $this->travel(11)->minutes();

    $sizes = collect($this->getJson('/spyglass/api/queue')->assertOk()->json('widgets'))->firstWhere('key', 'sizes');

    expect(collect($sizes['columns'])->firstWhere('key', 'stuck')['tones'])->toBe(['Stuck' => 'error'])
        ->and(collect($sizes['columns'])->pluck('key')->all())->toBe(['connection', 'queue', 'pending', 'running', 'delayed', 'oldest_pending', 'stuck'])
        ->and(collect($sizes['rows'])->map(fn (array $row) => [$row['queue'], $row['oldest_pending'], $row['stuck']])->all())->toBe([
            ['default', 660_000, 'Stuck'],
            ['emails', 0, null],
            ['default', null, 'Unavailable'],
        ]);
});

it('reads only the pending size and the oldest pending job of each queue, not the dashboard sizes', function () {
    $calls = new ArrayObject;
    config()->set('queue.connections.counting', ['driver' => 'counting']);
    Queue::extend('counting', fn () => new class($calls) implements ConnectorInterface
    {
        public function __construct(public ArrayObject $calls) {}

        public function connect(array $config)
        {
            return new class($this->calls, DB::connection(), 'jobs') extends DatabaseQueue
            {
                public function __construct(public ArrayObject $calls, ...$arguments)
                {
                    parent::__construct(...$arguments);
                }

                public function reservedSize($queue = null)
                {
                    $this->calls[] = 'reserved';

                    return parent::reservedSize($queue);
                }

                public function delayedSize($queue = null)
                {
                    $this->calls[] = 'delayed';

                    return parent::delayedSize($queue);
                }
            };
        }
    });
    heartbeatQueue('counting', 'default');

    expect(collect(app(QueueQueries::class)->heartbeats())->firstWhere('connection', 'counting'))->toMatchArray(['pending' => 0])
        ->and($calls->getArrayCopy())->toBe([]);

    app(QueueQueries::class)->sizes(now()->subDay());

    expect($calls->getArrayCopy())->toBe(['reserved', 'delayed']);
});
