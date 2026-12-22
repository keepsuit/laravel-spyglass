<?php

namespace Keepsuit\Spyglass\Modules\Queue;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Candidates;
use Keepsuit\Spyglass\Support\QueueName;
use Throwable;

/**
 * Read side of the queue module. Every query is bounded, except the queue list of the heartbeats.
 *
 * @phpstan-type QueueSize array{connection: string, queue: string, pending: ?int, running: ?int, delayed: ?int, oldest_pending_seconds: ?int, stuck_after_seconds: int, stuck: ?bool}
 * @phpstan-type QueueHeartbeat array{connection: string, queue: string, pending: ?int, oldest_pending_seconds: ?int, stuck_after_seconds: int, stuck: ?bool}
 *
 * @internal
 */
class QueueQueries
{
    public const int MAX_SERIES_ROWS = 5000;

    public const int MAX_QUEUES = 20;

    protected const int SIZES_FOR = 5;

    protected const array COUNTERS = ['queued', 'processed', 'failed', 'released', 'timed_out', 'duration_sum', 'duration_max'];

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Counters per stored 5-minute bucket, oldest first, with buckets in UTC; only buckets with counts. Beyond the row limit the oldest buckets are left out.
     *
     * @param  list<'queue'|'job'>  $groupBy
     * @param  array{connection?: string, queue?: string, job?: string, scope?: string}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function series(CarbonInterface $from, CarbonInterface $to, array $groupBy = [], array $filters = []): Collection
    {
        $rows = $this->aggregates($from, $to, ['bucket', ...$this->groupColumns($groupBy)], $filters)
            ->orderByDesc('bucket')
            // One more row tells whether the limit cut the oldest bucket, which would show partial counters.
            ->limit(self::MAX_SERIES_ROWS + 1)
            ->get();

        if ($rows->count() > self::MAX_SERIES_ROWS) {
            $oldest = $rows->pop()?->bucket;
            $rows = $rows->reject(fn (object $row) => $row->bucket === $oldest);
        }

        return $rows->reverse()->values()->map($this->castCounters(...));
    }

    /**
     * Counters over the whole range, busiest first.
     *
     * @param  list<'queue'|'job'>  $groupBy
     * @param  array{connection?: string, queue?: string, job?: string, scope?: string}  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function totals(CarbonInterface $from, CarbonInterface $to, array $groupBy = ['queue'], array $filters = [], int $limit = 100): Collection
    {
        return $this->aggregates($from, $to, $this->groupColumns($groupBy), $filters)
            ->orderByRaw("sum(case when kind <> 'queue:queued' then count else 0 end) desc")
            ->limit($this->clamp($limit, 1000))
            ->get()
            ->map($this->castCounters(...));
    }

    /**
     * Failed jobs index, newest first. The payload and the stack trace stay in the failer: see `failedJob()`.
     *
     * @param  array{uuid?: string, connection?: string, queue?: string, job?: string, scope?: string, from?: CarbonInterface}  $filters
     * @return LengthAwarePaginator<int, object>
     */
    public function failedJobs(array $filters = [], int $perPage = 25, int $page = 1): LengthAwarePaginator
    {
        return $this->failedJobsTable()
            ->where($this->filters($filters))
            ->when($filters['from'] ?? null, fn (Builder $query, CarbonInterface $from) => $query->where('failed_at', '>=', Spyglass::utc($from)))
            ->orderByDesc('failed_at')
            ->orderByDesc('id')
            ->paginate($this->clamp($perPage, 100), page: $page);
    }

    public function countFailedJobs(): int
    {
        return $this->spyglass->connection()->table(QueueModule::FAILED_JOBS)->count();
    }

    /**
     * Job classes with failed jobs since `$since`: those among `$jobs`, and up to `$limit` others, latest failure first,
     * with a failure in the last `Candidates::RECENT` minutes and kept by `$candidate`. Each with `count`, `recent` (those
     * of the last `Candidates::RECENT` minutes), `last_failed_at` and the `uuid` of its latest failed job.
     *
     * @param  list<string>  $jobs
     * @param  Closure(object): bool  $candidate
     * @return list<object>
     */
    public function failedJobClasses(CarbonInterface $since, array $jobs, int $limit, Closure $candidate): array
    {
        $recent = Spyglass::utc(Date::now()->subMinutes(Candidates::RECENT));

        $table = QueueModule::FAILED_JOBS;

        return Candidates::of(
            fn (?array $keys) => $this->spyglass->connection()->table($table)
                ->select('job')
                ->selectRaw('count(*) as count, max(failed_at) as last_failed_at')
                ->selectRaw('sum(case when failed_at >= ? then 1 else 0 end) as recent', [$recent])
                ->selectSub(fn (Builder $query) => $query->from("{$table} as latest")->select('latest.uuid')->whereColumn('latest.job', "{$table}.job")->orderByDesc('latest.failed_at')->orderByDesc('latest.id')->limit(1), 'uuid')
                ->where('failed_at', '>=', Spyglass::utc($since))
                ->when($keys !== null, fn (Builder $query) => $query->whereIn('job', $keys), fn (Builder $query) => $query->havingRaw('max(failed_at) >= ?', [$recent]))
                ->groupBy('job'),
            $jobs,
            'job',
            'last_failed_at',
            $this->clamp($limit, 100),
            $candidate,
        );
    }

    /**
     * Failed jobs since `$since` per job class, most first, with `job` and `count`.
     *
     * @return list<object>
     */
    public function failedJobCounts(CarbonInterface $since): array
    {
        return array_values($this->spyglass->connection()->table(QueueModule::FAILED_JOBS)
            ->select('job')
            ->selectRaw('count(*) as count')
            ->where('failed_at', '>=', Spyglass::utc($since))
            ->groupBy('job')
            ->orderByDesc('count')
            ->orderBy('job')
            ->get()
            ->all());
    }

    /**
     * The queue heartbeats of every queue seen within the counters retention and of the default queue, with the age
     * in seconds of their oldest pending job (0 without one) and whether it waited longer than their `stuck_after`.
     * `oldest_pending_seconds` and `stuck` are null when the driver cannot report them. Empty when the queue module is
     * disabled. On redis the age counts from when the job was queued, delay and releases included.
     *
     * @return list<QueueHeartbeat>
     */
    public function heartbeats(): array
    {
        if (! $this->spyglass->enabled(QueueModule::name())) {
            return [];
        }

        // Longer than the dashboard's day: a queue stuck for days may see no new job queued.
        $days = QueueModule::config('retention.counters');
        $since = Date::now()->subDays(is_numeric($days) ? (int) $days : 7);

        return $this->spyglass->remember($this->cacheKey('heartbeats:v1', $since, null), self::SIZES_FOR, fn () => array_values($this->queues($since, null)
            ->concat($this->defaultQueues())
            ->unique(fn (array $queue) => $queue['connection']."\0".$queue['queue'])
            ->sortBy([['connection', 'asc'], ['queue', 'asc']])
            ->map(fn (array $queue) => $this->heartbeat($queue['connection'], $queue['queue']))
            ->all()));
    }

    /**
     * The default queue, even before its first job, on each connection that can store its jobs.
     *
     * @return list<array{connection: string, queue: string}>
     */
    protected function defaultQueues(): array
    {
        return array_values(collect($this->backendConnections((string) config('queue.default')))
            // They run the job in the dispatching process: nothing ever waits in them.
            ->reject(fn (string $connection) => in_array(config("queue.connections.{$connection}.driver"), ['sync', 'null', 'deferred', 'background'], true))
            ->map(fn (string $connection) => ['connection' => $connection, 'queue' => QueueName::of($connection, null)])
            ->all());
    }

    /**
     * Scopes of the failed jobs, for filter suggestions.
     *
     * @return list<string>
     */
    public function scopes(int $limit = 100): array
    {
        return array_values($this->spyglass->connection()->table(QueueModule::FAILED_JOBS)
            ->whereNotNull('scope')
            ->distinct()
            ->orderBy('scope')
            ->limit($this->clamp($limit, 100))
            ->pluck('scope')
            ->map(fn ($scope) => (string) $scope)
            ->all());
    }

    /**
     * The failer record (connection, queue, payload, exception) with the index columns, `uuid` and `failed_at`
     * as a UTC string. Null when it is gone from the failer, and the index row is removed.
     *
     * @return array<string, mixed>|null
     */
    public function failedJob(string $uuid): ?array
    {
        $record = app(FailedJobProviderInterface::class)->find($uuid);

        if ($record === null) {
            $this->forgetIndexRow($uuid);

            return null;
        }

        $index = $this->failedJobsTable()->where('uuid', $uuid)->first();

        return [
            ...(array) $record,
            ...array_diff_key((array) $index, ['id' => true]),
            'uuid' => $uuid,
            // The failer stores it in the application's timezone.
            'failed_at' => Date::parse(data_get($record, 'failed_at'), config('app.timezone'))->utc()->toDateTimeString(),
        ];
    }

    /**
     * Current sizes of the first `$limit` queues seen since `$since`, for the dashboard, with their queue heartbeat. A
     * value is null when the driver cannot report it.
     *
     * @return Collection<int, QueueSize>
     */
    public function sizes(CarbonInterface $since, int $limit = self::MAX_QUEUES): Collection
    {
        return collect($this->spyglass->remember($this->cacheKey('sizes:v3', $since, $limit), self::SIZES_FOR, fn () => array_values($this->queues($since, $limit)
            ->sortBy([['connection', 'asc'], ['queue', 'asc']])
            ->map(fn (array $queue) => $this->queueSizes($queue['connection'], $queue['queue']))
            ->all())));
    }

    /**
     * Each size is a call to the queue backend, repeated by every dashboard refresh and scrape.
     */
    protected function cacheKey(string $name, CarbonInterface $since, ?int $limit): string
    {
        return "spyglass:queue:{$name}:".sha1(serialize([intdiv($since->getTimestamp(), 300), $limit]));
    }

    /**
     * Queues seen since `$since`, at most `$limit` of them (null: all).
     *
     * @return Collection<int, array{connection: string, queue: string}>
     */
    public function queues(CarbonInterface $since, ?int $limit = self::MAX_QUEUES): Collection
    {
        return $this->spyglass->connection()->table(Buckets::TABLE)
            ->whereIn('kind', QueueModule::kinds())
            ->where('scope', '')
            ->where('bucket', '>=', Spyglass::utc($since))
            ->distinct()
            ->orderBy('tag')
            ->when($limit !== null, fn (Builder $query) => $query->limit((int) $limit))
            ->pluck('tag')
            ->map(fn ($tag) => self::queue((string) $tag));
    }

    /**
     * The connection and queue of a `connection:queue` tag, split at the first `:` as Laravel splits `connection:queue`.
     *
     * @return array{connection: string, queue: string}
     */
    protected static function queue(string $tag): array
    {
        [$connection, $queue] = explode(':', $tag, 2) + [1 => ''];

        return ['connection' => $connection, 'queue' => $queue];
    }

    /**
     * @return QueueSize
     */
    protected function queueSizes(string $connection, string $queue): array
    {
        $heartbeat = $this->heartbeat($connection, $queue);

        return [
            'connection' => $connection,
            'queue' => $queue,
            'pending' => $heartbeat['pending'],
            'running' => $this->size(fn () => Queue::connection($connection)->reservedSize($queue)),
            'delayed' => $this->size(fn () => Queue::connection($connection)->delayedSize($queue)),
            'oldest_pending_seconds' => $heartbeat['oldest_pending_seconds'],
            'stuck_after_seconds' => $heartbeat['stuck_after_seconds'],
            'stuck' => $heartbeat['stuck'],
        ];
    }

    /**
     * @return QueueHeartbeat
     */
    protected function heartbeat(string $connection, string $queue): array
    {
        $thresholds = (array) QueueModule::config('stuck_after', []);
        $stuckAfter = (int) $this->failoverAliases($connection)
            ->prepend($connection)
            ->map(fn (string $name) => $thresholds["{$name}:{$queue}"] ?? null)
            ->first(fn ($value) => $value !== null, $thresholds['*'] ?? 600);
        $pending = $this->size(fn () => Queue::connection($connection)->pendingSize($queue));
        $oldest = $this->oldestPending($connection, $queue, $pending);

        return [
            'connection' => $connection,
            'queue' => $queue,
            'pending' => $pending,
            'oldest_pending_seconds' => $oldest,
            'stuck_after_seconds' => $stuckAfter,
            'stuck' => $oldest === null ? null : $oldest > $stuckAfter,
        ];
    }

    /**
     * Seconds since the oldest pending job was created, 0 when the queue has none. Null when the driver cannot report
     * it, including a pending job without a creation time, such as a raw redis payload.
     */
    protected function oldestPending(string $connection, string $queue, ?int $pending): ?int
    {
        if (! $this->reportsOldestPending($connection)) {
            return null;
        }

        try {
            $created = Queue::connection($connection)->creationTimeOfOldestPendingJob($queue);
        } catch (Throwable) {
            return null;
        }

        if (is_numeric($created)) {
            return max(0, now()->getTimestamp() - (int) $created);
        }

        return $pending === 0 ? 0 : null;
    }

    /**
     * A failover connection reads its first connection.
     */
    protected function reportsOldestPending(string $connection): bool
    {
        return in_array(config('queue.connections.'.$this->backendConnection($connection).'.driver'), ['database', 'redis'], true);
    }

    /**
     * The connection that stores the jobs: a failover connection pushes to its first connection while it works.
     */
    protected function backendConnection(string $connection): string
    {
        return $this->backendConnections($connection)[0] ?? $connection;
    }

    /**
     * Every connection that can store the jobs of a failover connection: a job moves to a later one when the first fails.
     *
     * @return list<string>
     */
    public function backendConnections(string $connection, int $depth = 0): array
    {
        // Bounded: failover connections can point at each other.
        if ($depth >= 5 || config("queue.connections.{$connection}.driver") !== 'failover') {
            return [$connection];
        }

        return array_values(collect((array) config("queue.connections.{$connection}.connections"))
            ->filter(fn ($listed) => is_string($listed))
            ->flatMap(fn (string $listed) => $this->backendConnections($listed, $depth + 1))
            ->unique()
            ->all());
    }

    /**
     * The failover connections that reach `$connection`, whose `stuck_after` keys apply to it too.
     *
     * @return Collection<int, string>
     */
    protected function failoverAliases(string $connection): Collection
    {
        return collect((array) config('queue.connections'))
            ->filter(fn ($config) => data_get($config, 'driver') === 'failover')
            ->keys()
            ->map(strval(...))
            ->filter(fn (string $alias) => in_array($connection, $this->backendConnections($alias), true))
            ->values();
    }

    public function retry(string $uuid): Outcome
    {
        return $this->runOnFailedJob('queue:retry', $uuid);
    }

    public function forget(string $uuid): Outcome
    {
        return $this->runOnFailedJob('queue:forget', $uuid);
    }

    protected function runOnFailedJob(string $command, string $uuid): Outcome
    {
        $failer = app(FailedJobProviderInterface::class);
        $record = $failer->find($uuid);

        // `queue:retry` exits with 0 for an unknown id.
        if ($record === null) {
            $this->forgetIndexRow($uuid);

            return Outcome::Missing;
        }

        $startedAt = now();

        try {
            // A single id: `queue:forget` takes one on Laravel 12 and casts it to a list on 13.
            $exitCode = Artisan::call($command, ['id' => $uuid]);
        } catch (Throwable $e) {
            report($e);

            return Outcome::Failed;
        }

        $gone = $failer->find($uuid) === null;

        if ($exitCode !== 0 || ($command === 'queue:forget' && ! $gone)) {
            return Outcome::Failed;
        }

        // A retried job may already have failed again, with the same uuid: its row stays.
        if ($gone) {
            $this->forgetIndexRow($uuid, $startedAt);
        }

        return Outcome::Done;
    }

    /**
     * Rows added from the failer have no fingerprint, and no exception class when it cannot be read.
     */
    protected function failedJobsTable(): Builder
    {
        return $this->spyglass->connection()->table(QueueModule::FAILED_JOBS)
            ->select(['id', 'uuid', 'connection', 'queue', 'job', 'attempts', 'exception_class', 'fingerprint', 'scope', 'context', 'failed_at']);
    }

    protected function forgetIndexRow(string $uuid, ?CarbonInterface $failedBefore = null): void
    {
        $this->spyglass->connection()->table(QueueModule::FAILED_JOBS)
            ->where('uuid', $uuid)
            ->when($failedBefore, fn (Builder $query, CarbonInterface $before) => $query->where('failed_at', '<=', Spyglass::utc($before)))
            ->delete();
    }

    /**
     * @param  list<string>  $groups
     * @param  array{connection?: string, queue?: string, job?: string, scope?: string}  $filters
     */
    protected function aggregates(CarbonInterface $from, CarbonInterface $to, array $groups, array $filters): Builder
    {
        [$connection, $queue] = [$filters['connection'] ?? null, $filters['queue'] ?? null];

        return $this->spyglass->connection()->table(Buckets::TABLE)
            ->select($groups)
            // A column per counter, as the dashboard reads them.
            ->selectRaw("sum(case when kind = 'queue:queued' then count else 0 end) as queued, "
                ."sum(case when kind = 'queue:processed' then count else 0 end) as processed, "
                ."sum(case when kind = 'queue:failed' then count else 0 end) as failed, "
                ."sum(case when kind = 'queue:released' then count else 0 end) as released, "
                ."sum(case when kind = 'queue:timed_out' then count else 0 end) as timed_out, "
                .'sum(sum) as duration_sum, max(max) as duration_max')
            ->whereIn('kind', QueueModule::kinds())
            ->whereBetween('bucket', [Spyglass::utc($from), Spyglass::utc($to)])
            // Unfiltered reads take the total rows: summing scoped rows too would count jobs twice.
            ->where('scope', $filters['scope'] ?? '')
            ->when(isset($filters['job']), fn (Builder $query) => $query->where('subject', $filters['job'] ?? null))
            ->when($connection !== null && $queue !== null, fn (Builder $query) => $query->where('tag', "{$connection}:{$queue}"))
            ->when(($connection === null) !== ($queue === null), fn (Builder $query) => $query->whereRaw($this->tagPart($connection !== null).' = ?', [$connection ?? $queue]))
            ->when($groups !== [], fn (Builder $query) => $query->groupBy($groups));
    }

    /**
     * The connection (before the first `:` of the tag) or the queue (after it), in SQL: the column's collation decides
     * case, as for the failed jobs filter.
     *
     * @return literal-string
     */
    protected function tagPart(bool $connection): string
    {
        return match ($this->spyglass->connection()->getDriverName()) {
            'mysql', 'mariadb' => $connection ? "substring_index(tag, ':', 1)" : "substr(tag, locate(':', tag) + 1)",
            'pgsql' => $connection ? "split_part(tag, ':', 1)" : "substr(tag, strpos(tag, ':') + 1)",
            default => $connection ? "substr(tag, 1, instr(tag, ':') - 1)" : "substr(tag, instr(tag, ':') + 1)",
        };
    }

    /**
     * The tag holds the connection and the queue: queue names are only unique within a connection.
     *
     * @param  list<'queue'|'job'>  $groupBy
     * @return list<string>
     */
    protected function groupColumns(array $groupBy): array
    {
        return array_map(fn (string $group) => $group === 'queue' ? 'tag' : 'subject', $groupBy);
    }

    /**
     * @param  array{uuid?: string, connection?: string, queue?: string, job?: string, scope?: string}  $filters
     * @return array<string, string>
     */
    protected function filters(array $filters): array
    {
        return array_intersect_key($filters, array_flip(['uuid', 'connection', 'queue', 'job', 'scope']));
    }

    /**
     * Sums come back as strings on some drivers. The tag and subject become `connection`, `queue` and `job`.
     *
     * @return array<string, mixed>
     */
    protected function castCounters(object $row): array
    {
        $row = (array) $row;
        $groups = [
            ...(isset($row['tag']) ? self::queue((string) $row['tag']) : []),
            ...(isset($row['subject']) ? ['job' => (string) $row['subject']] : []),
        ];

        foreach (self::COUNTERS as $column) {
            $row[$column] = (int) $row[$column];
        }

        return [...$groups, ...array_diff_key($row, ['tag' => true, 'subject' => true])];
    }

    /**
     * Laravel ignores a negative limit, which would drop the `LIMIT` clause.
     *
     * @return positive-int
     */
    protected function clamp(int $limit, int $max): int
    {
        return max(1, min($limit, $max));
    }

    /**
     * @param  callable(): int  $size
     */
    protected function size(callable $size): ?int
    {
        try {
            return $size();
        } catch (Throwable) {
            return null;
        }
    }
}
