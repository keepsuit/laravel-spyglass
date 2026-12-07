<?php

namespace Keepsuit\Spyglass\Support;

use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Spyglass;

/**
 * Signals that something stopped without producing any event: the scheduler heartbeat, the last run of
 * `spyglass:monitor`, the last evaluation of the alerts, and the queue heartbeats, the age of the oldest pending job of each queue.
 *
 * @phpstan-import-type QueueHeartbeat from QueueQueries
 *
 * @internal
 */
class Heartbeats
{
    /** A row of `spyglass_groups`, which survives a cache flush and is shared by every process. */
    protected const string KIND = 'heartbeat';

    public function __construct(protected Spyglass $spyglass) {}

    public function recordScheduler(): void
    {
        $this->record('scheduler');
    }

    /**
     * Seconds since the last run of `spyglass:monitor`. Null when it never ran.
     */
    public function schedulerAge(): ?int
    {
        return $this->age('scheduler');
    }

    public function recordAlerts(): void
    {
        $this->record('alerts');
    }

    /**
     * Seconds since the alerts were last evaluated. Null when never.
     */
    public function alertsAge(): ?int
    {
        return $this->age('alerts');
    }

    protected function record(string $name): void
    {
        $this->spyglass->connection()->table(Sources::GROUPS)->upsert(
            ['kind' => self::KIND, 'signature' => sha1($name), 'source_type' => '', 'source_hash' => '', 'last_seen_at' => Date::now('UTC')->format('Y-m-d H:i:s.v')],
            ['kind', 'signature', 'source_type', 'source_hash'],
            ['last_seen_at'],
        );
    }

    protected function age(string $name): ?int
    {
        $last = $this->spyglass->connection()->table(Sources::GROUPS)
            ->where('kind', self::KIND)
            ->where('signature', sha1($name))
            ->value('last_seen_at');

        return $last === null ? null : max(0, (int) Date::parse($last, 'UTC')->diffInSeconds(Date::now('UTC')));
    }

    /**
     * The queue heartbeats of every queue seen within the aggregates retention and of the default queue, with the age
     * in seconds of their oldest pending job (0 without one) and whether it waited longer than their `stuck_after`.
     * `oldest_pending_seconds` and `stuck` are null when the driver cannot report them. Empty when the queue module is
     * disabled. On redis the age counts from the dispatch, delay and releases included.
     *
     * @return list<QueueHeartbeat>
     */
    public function queues(): array
    {
        if (! $this->spyglass->enabled(QueueModule::name())) {
            return [];
        }

        // Longer than the dashboard's day: a queue stuck for days may see no new dispatch.
        $days = QueueModule::config('retention.aggregates');
        $since = Date::now()->subDays(is_numeric($days) ? (int) $days : 7);
        $keys = array_flip(['connection', 'queue', 'pending', 'oldest_pending_seconds', 'stuck_after_seconds', 'stuck']);
        // Even never dispatched to since Spyglass was installed. Where the jobs are stored, as the dispatches record it.
        $queries = app(QueueQueries::class);
        $defaults = array_values(collect($queries->backendConnections((string) config('queue.default')))
            // They run the job in the dispatching process: nothing ever waits in them.
            ->reject(fn (string $connection) => in_array(config("queue.connections.{$connection}.driver"), ['sync', 'null', 'deferred', 'background'], true))
            ->map(fn (string $connection) => ['connection' => $connection, 'queue' => app(QueueModule::class)->queueName($connection, null)])
            ->all());

        return array_values($queries->sizes($since, null, $defaults)->map(fn (array $queue) => array_intersect_key($queue, $keys))->all());
    }
}
