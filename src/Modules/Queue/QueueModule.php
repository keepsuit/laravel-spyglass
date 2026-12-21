<?php

namespace Keepsuit\Spyglass\Modules\Queue;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobPopping;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\Failed\DatabaseFailedJobProvider;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\FileFailedJobProvider;
use Illuminate\Queue\Failed\NullFailedJobProvider;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Health\Check;
use Keepsuit\Spyglass\Health\Result;
use Keepsuit\Spyglass\Http\Controllers\QueueController;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Status\Summary;
use Keepsuit\Spyglass\Storage\Buffer;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Candidates;
use Keepsuit\Spyglass\Support\ExceptionFingerprint;
use Keepsuit\Spyglass\Support\JobName;
use Keepsuit\Spyglass\Support\QueueName;
use Keepsuit\Spyglass\Support\Text;
use Throwable;
use WeakMap;

/**
 * Sync jobs are left out: they are never queued and never reach the failer.
 *
 * @internal
 */
class QueueModule extends Module
{
    public const string FAILED_JOBS = 'spyglass_queue_failed_jobs';

    public const array COUNTERS = ['queued' => 'Queued', 'processed' => 'Processed', 'failed' => 'Failed', 'released' => 'Released', 'timed_out' => 'Timed out'];

    public static function name(): string
    {
        return 'queue';
    }

    /**
     * The kinds of the counters in `spyglass_buckets`, by counter.
     *
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        return array_map(fn (string $counter) => "queue:{$counter}", array_combine(array_keys(self::COUNTERS), array_keys(self::COUNTERS)));
    }

    /**
     * Attempts in progress, until counted. Keyed by the job instance, which is the same object
     * in every event of an attempt, so nested sync jobs and a missed end event cannot leak state.
     *
     * @var WeakMap<Job, array{started: int|float, queue: string, scope: ?string, context: ?string}>
     */
    protected WeakMap $attempts;

    /**
     * The queues this worker was started on, as the app names them.
     *
     * @var array{string, string}|null [connection, comma-separated queues]
     */
    protected ?array $workerQueues = null;

    public function __construct()
    {
        $this->attempts = new WeakMap;
    }

    public function boot(): void
    {
        $this->listen(JobQueued::class, function (JobQueued $event) {
            $payload = json_decode($event->payload, true);

            $this->count(
                $event->connectionName,
                QueueName::of($event->connectionName, $event->queue),
                JobName::from($payload),
                'queued',
                static::config('counters_by_scope') ? Spyglass::captureContext()['scope'] : null,
            );
        });

        $this->listen(WorkerStarting::class, fn (WorkerStarting $event) => $this->workerQueues = [$event->connectionName, (string) $event->queue]);

        // Carries the queues since Laravel 13, also for `queue:work --once`, which skips `WorkerStarting`.
        $this->listen(JobPopping::class, function (JobPopping $event) {
            if (isset($event->queue)) {
                $this->workerQueues = [$event->connectionName, (string) $event->queue];
            }
        });

        // Laravel hydrates the Context from the payload before this runs. Tenancy may revert it before the job fails.
        $this->listen(JobProcessing::class, function (JobProcessing $event) {
            if (! $event->job instanceof SyncJob) {
                $this->attempts[$event->job] = ['started' => hrtime(true), 'queue' => $this->workerQueueName($event->job), ...Spyglass::captureContext()];
            }
        });

        $this->listen(JobFailed::class, fn (JobFailed $event) => $this->recordFailure($event, app(FailedJobProviderInterface::class)));

        // `JobProcessed` also fires after a manual `fail()` or `release()` and when max tries are exceeded,
        // so the outcome is read from the job state when the attempt ends. A job that deleted itself and
        // then threw is neither failed nor released.
        $this->listen(JobAttempted::class, fn (JobAttempted $event) => $this->countAttempt(
            $event->job,
            match (true) {
                $event->job->hasFailed() => 'failed',
                $event->job->isReleased() => 'released',
                ! $event->successful() => 'failed',
                default => 'processed',
            },
        ));

        // On timeout the worker exits right after this event, so `JobAttempted` never fires and the
        // attempt, and the failed row of a last try, are stored now.
        $this->listen(JobTimedOut::class, function (JobTimedOut $event) {
            $this->countAttempt($event->job, $event->job->hasFailed() ? 'failed' : 'timed_out');

            Spyglass::flush();
        });
    }

    /**
     * Jobs report the queue the driver stores them in: an SQS URL with prefix and suffix, the target of a
     * queue forward. The worker pops its queues in order, so the first one stored where the job was is its own.
     */
    protected function workerQueueName(Job $job): string
    {
        $connection = $job->getConnectionName();
        $stored = $job->getQueue();

        if ($this->workerQueues !== null && $this->workerQueues[0] === $connection) {
            $queue = Queue::connection($connection);

            foreach (explode(',', $this->workerQueues[1]) as $name) {
                if ($name === $stored || (method_exists($queue, 'getQueue') && $queue->getQueue($name) === $stored)) {
                    return QueueName::of($connection, $name);
                }
            }
        }

        return QueueName::of($connection, $stored);
    }

    /**
     * Recording must never break the host: an exception in a `JobQueued` listener reaches the dispatching
     * code after the job is stored, and one in `JobFailed` would skip the failer, whose listener runs later.
     *
     * @param  class-string  $event
     */
    protected function listen(string $event, Closure $listener): void
    {
        Event::listen($event, function (object $payload) use ($listener) {
            try {
                $listener($payload);
            } catch (Throwable $e) {
                Spyglass::report('Spyglass failed to record a queue event', $e);
            }
        });
    }

    public function prunable(): array
    {
        return [
            Buckets::TABLE => ['column' => 'bucket', 'retention' => 'counters', 'kind' => array_values(self::kinds())],
            self::FAILED_JOBS => ['column' => 'failed_at', 'retention' => 'failed_jobs'],
        ];
    }

    /**
     * Reconcile the failed jobs index with the failer: remove rows whose job is no longer there (retried or
     * deleted outside Spyglass) and add the jobs that failed while Spyglass was not recording.
     */
    public function prune(): array
    {
        return $this->reconcile(app(FailedJobProviderInterface::class));
    }

    /**
     * @return array<string, int|string>
     */
    protected function reconcile(FailedJobProviderInterface $failer): array
    {
        // Before the ids: a row indexed live after they are read would look missing.
        $lastId = Spyglass::connection()->table(self::FAILED_JOBS)->max('id') ?? 0;
        // Other providers may return a partial list, e.g. DynamoDB one page of results.
        $ids = $failer instanceof DatabaseUuidFailedJobProvider || $failer instanceof FileFailedJobProvider
            ? array_flip(array_map(strval(...), $failer->ids()))
            : null;

        $deleted = $this->pruneIndex($failer, $ids, (int) $lastId);

        return [
            self::FAILED_JOBS => $deleted,
            self::FAILED_JOBS.' (indexed from the failer)' => ($ids === null ? 0 : $this->indexMissing($failer, $ids)).' added',
        ];
    }

    /**
     * @param  array<string, int>|null  $ids  the failer's ids as keys, null when it cannot list them all
     * @param  int  $lastId  the newest index row before the ids were read
     */
    protected function pruneIndex(FailedJobProviderInterface $failer, ?array $ids, int $lastId): int
    {
        $db = Spyglass::connection();
        $deleted = 0;

        $db->table(self::FAILED_JOBS)->select(['id', 'uuid'])->where('id', '<=', $lastId)->chunkById(500, function ($rows) use ($failer, $ids, $db, &$deleted) {
            $missing = $rows->filter(fn (object $row) => $ids === null ? $failer->find($row->uuid) === null : ! isset($ids[$row->uuid]))->pluck('id');

            if ($missing->isNotEmpty()) {
                $deleted += $db->table(self::FAILED_JOBS)->whereIn('id', $missing)->delete();
            }
        });

        return $deleted;
    }

    /**
     * Index the failed jobs of the failer that the index lacks, except those the retention would prune.
     *
     * @param  array<string, int>  $ids
     */
    protected function indexMissing(FailedJobProviderInterface $failer, array $ids): int
    {
        $db = Spyglass::connection();
        $missing = array_keys(array_diff_key($ids, array_flip($db->table(self::FAILED_JOBS)->pluck('uuid')->all())));
        $days = static::config('retention.failed_jobs');
        $oldest = is_numeric($days) ? now('UTC')->subDays((int) $days)->toDateTimeString() : null;
        $added = 0;

        foreach (array_chunk($missing, 500) as $chunk) {
            $rows = [];

            foreach ($chunk as $uuid) {
                $record = $failer->find((string) $uuid);
                $row = $record === null ? null : $this->indexRow($record);

                if ($row !== null && ($oldest === null || $row['failed_at'] >= $oldest)) {
                    $rows[] = $row;
                }
            }

            // Ignoring duplicates: a worker may have indexed the same job meanwhile.
            foreach ($rows === [] ? [] : array_chunk($rows, Buffer::chunkSize($rows[0])) as $insert) {
                $added += $db->table(self::FAILED_JOBS)->insertOrIgnore($insert);
            }
        }

        return $added;
    }

    /**
     * An index row from a failer record. The fingerprint needs the exception object, so it stays null.
     *
     * @return array<string, mixed>|null
     */
    protected function indexRow(object $record): ?array
    {
        $payload = json_decode((string) data_get($record, 'payload'), true);
        $uuid = data_get($record, 'id');

        if (! is_array($payload) || ! is_string($uuid)) {
            return null;
        }

        $context = $this->dispatchContext($payload);
        // Without the context the resolver would see an empty one, and may return a default scope.
        $captured = $context === null ? ['scope' => null, 'context' => null] : Spyglass::captureContext($context);

        return [
            'uuid' => $uuid,
            'connection' => Text::clip((string) data_get($record, 'connection'), 64),
            'queue' => Text::clip((string) data_get($record, 'queue'), 191),
            'job' => Text::clip(JobName::from($payload), 255),
            // The payload counts none on the database and SQS drivers, and a failed job ran at least once.
            'attempts' => max(1, (int) ($payload['attempts'] ?? 0)),
            'exception_class' => ($class = $this->exceptionClass((string) data_get($record, 'exception'))) === null ? null : Text::clip($class, 255),
            'fingerprint' => null,
            'scope' => $captured['scope'],
            'context' => $captured['context'],
            'failed_at' => $this->failedAt($record),
        ];
    }

    /**
     * The failer stores it in the application's timezone, which repeats an hour when DST ends: the file
     * failer also keeps the timestamp.
     */
    protected function failedAt(object $record): string
    {
        $timestamp = data_get($record, 'failed_at_timestamp');

        return (is_int($timestamp)
            ? Date::createFromTimestampUTC($timestamp)
            : Date::parse(data_get($record, 'failed_at'), config('app.timezone'))->utc()
        )->toDateTimeString();
    }

    /**
     * The configured context keys of the Laravel Context dehydrated in the payload at dispatch. Null when the
     * payload has none, or when a configured value cannot be read: the scope would be derived from a partial context.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<string, mixed>|null
     */
    protected function dispatchContext(array $payload): ?array
    {
        $data = $payload['illuminate:log:context']['data'] ?? null;

        if (! is_array($data)) {
            return null;
        }

        $context = [];

        // In the order the values were added, as `Context::only()` passes them live.
        foreach (array_intersect_key($data, array_flip((array) config('spyglass.context', []))) as $key => $serialized) {
            $value = $this->plainValue($serialized);

            if ($value === null) {
                return null;
            }

            $context[$key] = $value[0];
        }

        return $context;
    }

    /**
     * The value of a serialized Context entry, wrapped to tell a `null` value from a failure. Null for what cannot be
     * restored here without side effects: objects (models, dates) at any depth, and anything unreadable.
     *
     * @return array{mixed}|null
     */
    protected function plainValue(mixed $serialized): ?array
    {
        if (! is_string($serialized)) {
            return null;
        }

        $value = @unserialize($serialized, ['allowed_classes' => false]);

        if ($value === false && $serialized !== 'b:0;') {
            return null;
        }

        $plain = ! is_object($value);

        if ($plain && is_array($value)) {
            try {
                array_walk_recursive($value, function (mixed $item) use (&$plain) {
                    $plain = $plain && ! is_object($item);
                });
            } catch (Throwable) {
                // A recursive array.
                return null;
            }
        }

        return $plain ? [$value] : null;
    }

    /**
     * The class of the thrown exception in an exception cast to string: `Class: message in file:line`, or
     * `Class in file:line` without a message. The last block is the thrown one, after its previous exceptions.
     */
    protected function exceptionClass(string $exception): ?string
    {
        // Only after a trace: a message may hold the separator.
        $blocks = preg_split('/(?<=\{main\})\n\nNext /', $exception) ?: [$exception];
        $block = Str::of(end($blocks))->before("\nStack trace:")->toString();

        return preg_match('/\A([A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*)(?:: .*)? in \S.*:\d+\z/s', $block, $matches) === 1 ? $matches[1] : null;
    }

    protected function recordFailure(JobFailed $event, FailedJobProviderInterface $failer): void
    {
        $job = $event->job;
        $uuid = $job->uuid();

        // The index mirrors the failer by uuid. The null failer stores nothing, the legacy database one
        // is keyed by an auto-increment id.
        if ($job instanceof SyncJob || $uuid === null || $failer instanceof NullFailedJobProvider || $failer instanceof DatabaseFailedJobProvider) {
            return;
        }

        $snapshot = $this->attempts[$job] ?? ['queue' => $this->workerQueueName($job), ...Spyglass::captureContext()];

        // `queue:retry` keeps the uuid, so a retried job that fails again updates its row.
        Spyglass::upsert(self::FAILED_JOBS, ['uuid' => $uuid], values: [
            'connection' => Text::clip($event->connectionName, 64),
            'queue' => Text::clip($snapshot['queue'], 191),
            'job' => Text::clip(JobName::from($job->payload()), 255),
            'attempts' => $job->attempts(),
            'exception_class' => Text::clip($event->exception::class, 255),
            'fingerprint' => ExceptionFingerprint::for($event->exception),
            'scope' => $snapshot['scope'] === null ? null : Text::clip($snapshot['scope'], 191),
            'context' => $snapshot['context'],
            'failed_at' => now()->utc()->toDateTimeString(),
        ]);
    }

    /**
     * @param  'processed'|'failed'|'released'|'timed_out'  $outcome
     */
    protected function countAttempt(Job $job, string $outcome): void
    {
        // Counted once: a timeout can be followed by `JobAttempted` when the worker is not killed.
        if (! isset($this->attempts[$job])) {
            return;
        }

        $attempt = $this->attempts[$job];
        unset($this->attempts[$job]);

        $this->count(
            $job->getConnectionName(),
            $attempt['queue'],
            JobName::from($job->payload()),
            $outcome,
            $attempt['scope'],
            (int) round((hrtime(true) - $attempt['started']) / 1e6),
        );
    }

    /**
     * @param  'queued'|'processed'|'failed'|'released'|'timed_out'  $counter
     */
    protected function count(string $connection, string $queue, string $job, string $counter, ?string $scope, ?int $duration = null): void
    {
        // UTC, so the repeated hour when DST ends does not merge two buckets.
        $now = now()->utc();

        $increment = ['count' => 1, 'sum' => $duration ?? 0];
        $key = [
            'kind' => self::kinds()[$counter],
            // A string, so keys of the same bucket merge in the buffer.
            'bucket' => $now->setTimestamp(intdiv($now->getTimestamp(), 300) * 300)->toDateTimeString(),
            'tag' => Text::clip("{$connection}:{$queue}", 191),
            'subject' => Text::clip($job, 255),
        ];

        // The unscoped row is the total of every scope, so unfiltered reads never sum scoped rows.
        Spyglass::upsert(Buckets::TABLE, [...$key, 'scope' => ''], increment: $increment, max: ['max' => $duration ?? 0]);

        // Clipped first: a scope that clips to '' would count in the total twice.
        $scope = Text::clip($scope ?? '', 191);

        if ($scope !== '' && static::config('counters_by_scope')) {
            Spyglass::upsert(Buckets::TABLE, [...$key, 'scope' => $scope], increment: $increment, max: ['max' => $duration ?? 0]);
        }
    }

    public function routes(): void
    {
        Route::get('/', [QueueController::class, 'index']);
        Route::get('failed-jobs/{uuid}', [QueueController::class, 'show'])->name('failed-jobs.show');
        Route::post('failed-jobs/{uuid}/retry', [QueueController::class, 'retry'])->name('failed-jobs.retry');
        Route::post('failed-jobs/{uuid}/delete', [QueueController::class, 'delete'])->name('failed-jobs.delete');
    }

    public function overview(): array
    {
        $queries = app(QueueQueries::class);
        $from = Buckets::start(24, 300);
        $totals = $queries->totals($from, now(), [])->first() ?? [];
        $failed = $queries->failedJobs(perPage: Widget::LISTED);

        return [
            'metrics' => [
                Widget::metric('failed_jobs_total', 'Failed jobs', $failed->total(), link: 'queue', tone: $failed->total() > 0 ? 'error' : 'ok'),
                Widget::metric('processed_jobs', 'Jobs processed in 24h', $totals['processed'] ?? 0, link: 'queue'),
            ],
            'group' => Widget::group('queue', 'Queue', [
                self::chart($queries->series($from, now()), $from, 300, ['processed', 'failed'], label: 'Throughput in 24h'),
                Widget::table('failed_jobs', 'Latest failed jobs', [
                    Widget::field('job', 'Job', 'link'),
                    Widget::field('queue', 'Queue'),
                    Widget::field('exception_class', 'Exception'),
                    Widget::field('failed_at', 'Failed at', 'datetime'),
                ], array_map(fn (array $row) => [...$row, 'job' => JobName::link($row['job'])], app(\Keepsuit\Spyglass\Spyglass::class)->withScopeLabels($failed->items())), link: 'queue/failed-jobs/{uuid}', empty: 'No failed jobs.'),
            ], more: 'queue'),
        ];
    }

    public function status(CarbonInterface $since): Summary
    {
        $jobs = app(QueueQueries::class)->failedJobs(['from' => $since], perPage: Summary::LISTED);
        // Every queue, not only the stuck ones: a stuck queue fails no job, and its age is the only signal.
        $queues = app(QueueQueries::class)->heartbeats();
        $stuck = count(array_filter($queues, fn (array $queue) => $queue['stuck'] === true));

        return new Summary(
            "{$jobs->total()} failed jobs".($stuck > 0 ? ", {$stuck} stuck queues" : ''),
            $jobs->total() + $stuck,
            false,
            array_map(self::reportItem(...), app(\Keepsuit\Spyglass\Spyglass::class)->withScopeLabels($jobs->items())),
            'spyglass:jobs --failed',
            ['queues' => $queues],
        );
    }

    /**
     * Counters over time, in buckets of `$step` seconds.
     *
     * @param  iterable<array<string, mixed>>  $rows  as `QueueQueries::series()`
     * @param  list<string>  $keys
     * @param  list<string>  $filters
     * @return array<string, mixed>
     */
    public static function chart(iterable $rows, CarbonInterface $from, int $step, array $keys, array $filters = [], string $label = 'Throughput'): array
    {
        $lines = array_map(fn (string $key) => ['key' => $key, 'label' => self::COUNTERS[$key]], $keys);

        return Widget::series('throughput', $label, 'bucket', $lines, Buckets::fill($rows, $from, $step, $keys), $filters, step: $step);
    }

    /**
     * A failed job from the index, with its scope label, as an agent report lists it.
     *
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    public static function reportItem(array $job): array
    {
        return [
            'uuid' => $job['uuid'],
            'failed_at' => Text::iso($job['failed_at']),
            'job' => $job['job'],
            'connection' => $job['connection'],
            'queue' => $job['queue'],
            'attempts' => (int) $job['attempts'],
            'exception_class' => $job['exception_class'],
            ...(Spyglass::enabled('exceptions') ? ['fingerprint' => $job['fingerprint']] : []),
            'scope' => $job['scope'],
            'scope_label' => $job['scope_label'],
        ];
    }

    public function metrics(): array
    {
        $families = [];

        // Apart: the failed jobs stay exposed when the queue ages cannot be read, and the reverse.
        try {
            $queues = app(QueueQueries::class)->heartbeats();
            $labels = fn (array $queue) => ['connection' => $queue['connection'], 'queue' => $queue['queue']];

            array_push(
                $families,
                new Family(
                    'queue_oldest_pending_job_age_seconds',
                    'Age in seconds of the oldest pending job of the queue, 0 without one. Absent when the driver cannot report it.',
                    array_values(array_map(fn (array $queue) => [$labels($queue), (int) $queue['oldest_pending_seconds']], array_filter($queues, fn (array $queue) => $queue['oldest_pending_seconds'] !== null))),
                ),
                new Family(
                    'queue_oldest_pending_job_age_available',
                    'Whether the driver reports the age of the oldest pending job of the queue.',
                    array_map(fn (array $queue) => [$labels($queue), $queue['oldest_pending_seconds'] === null ? 0 : 1], $queues),
                ),
                new Family(
                    'queue_stuck_after_seconds',
                    'Seconds the oldest pending job of the queue can wait before the queue is stuck.',
                    array_map(fn (array $queue) => [$labels($queue), $queue['stuck_after_seconds']], $queues),
                ),
            );
        } catch (Throwable $e) {
            Spyglass::report('Spyglass could not read the queue ages for the metrics endpoint', $e);
        }

        try {
            $families[] = new Family('queue_failed_jobs', 'Failed jobs kept until retried, forgotten or pruned.', [[[], app(QueueQueries::class)->countFailedJobs()]]);
        } catch (Throwable $e) {
            Spyglass::report('Spyglass could not read the failed jobs for the metrics endpoint', $e);
        }

        return $families;
    }

    /**
     * Pending jobs of the queues seen in the last day, or of the default queue.
     */
    public function healthChecks(): array
    {
        $queues = [];

        if (app(\Keepsuit\Spyglass\Spyglass::class)->storageAvailable()) {
            try {
                foreach (app(QueueQueries::class)->queues(now()->subDay()) as $queue) {
                    $queues[] = [$queue['connection'], $queue['queue']];
                }
            } catch (Throwable) {
                // The database check already reports a storage that does not answer.
            }
        }

        if ($queues === []) {
            $connection = (string) config('queue.default');
            $queues[] = [$connection, (string) (config("queue.connections.{$connection}.queue") ?? 'default')];
        }

        $checks = [];

        foreach ($queues as [$connection, $queue]) {
            $checks[] = new Check("{$connection}:{$queue}", "Queue {$connection} / {$queue}", fn () => $this->pendingJobs($connection, $queue), 'pending');
        }

        return $checks;
    }

    protected function pendingJobs(string $connection, string $queue): Result
    {
        $backend = Queue::connection($connection);

        // Also the deferred and background drivers, which extend the sync one.
        if ($backend instanceof SyncQueue || $backend instanceof NullQueue) {
            return Result::info(message: 'Jobs on this connection are not queued.');
        }

        return Result::ok($backend->pendingSize($queue));
    }

    public function alerts(): array
    {
        return [
            // On redis a delayed job reaching the head reads stuck for a moment; a worker restart, for a few minutes.
            new Condition('stuck', $this->stuckQueues(...), grace: 15),
            new Condition('failed_jobs', $this->failedJobs(...), recovery: false, events: $this->failedJobCounts(...), cooldown: 1440),
        ];
    }

    /**
     * Stuck queues, by `connection:queue`. A queue whose age is unavailable is unknown, never ok.
     *
     * @return array<string, Alert|false>
     */
    protected function stuckQueues(): array
    {
        $results = [];

        foreach (app(QueueQueries::class)->heartbeats() as $queue) {
            if ($queue['stuck'] === null) {
                continue;
            }

            $name = "{$queue['connection']} / {$queue['queue']}";

            $results["{$queue['connection']}:{$queue['queue']}"] = $queue['stuck'] ? new Alert(
                subject: "Queue stuck: {$name}",
                resolved: "Queue no longer stuck: {$name}",
                lines: [
                    'Oldest pending job: '.Text::interval((int) $queue['oldest_pending_seconds']).' (threshold '.Text::interval($queue['stuck_after_seconds']).')',
                    'Pending jobs: '.$queue['pending'],
                ],
                path: 'queue?'.http_build_query(['queue' => $queue['queue']]),
                // The status report lists every queue heartbeat.
                prompt: 'overview?format=agent-markdown',
            ) : false;
        }

        return $results;
    }

    /**
     * Job classes with failed jobs at their threshold within the last minutes, failing until none failed since `$since`.
     *
     * @param  list<string>  $jobs  failing so far
     * @return array<string, Alert|false>
     */
    protected function failedJobs(array $jobs, CarbonInterface $since, int $limit): array
    {
        $minutes = Text::minutesSince($since);
        $threshold = Candidates::threshold(static::config('alerts.failed_jobs.threshold'), 1);
        $rows = app(QueueQueries::class)->failedJobClasses($since, $jobs, $limit, fn (object $row) => (int) data_get($row, 'recent') >= $threshold((string) data_get($row, 'job')));

        return Alert::forKeys($jobs, $rows, 'job', fn (object $row, string $job) => new Alert(
            subject: "Failed jobs: {$job}",
            resolved: "No failed jobs for {$minutes}: {$job}",
            lines: [
                "Failed in the last {$minutes}: ".data_get($row, 'count'),
                'Last failed: '.Text::datetime(data_get($row, 'last_failed_at')),
            ],
            path: 'queue?'.http_build_query(['job' => $job]),
            prompt: 'queue/failed-jobs/'.rawurlencode((string) data_get($row, 'uuid')).'?format=agent-markdown',
        ));
    }

    /**
     * @return list<string>
     */
    protected function failedJobCounts(CarbonInterface $since): array
    {
        return array_map(fn (object $row) => data_get($row, 'job').': '.data_get($row, 'count').' '.Str::plural('failed job', (int) data_get($row, 'count')), app(QueueQueries::class)->failedJobCounts($since));
    }
}
