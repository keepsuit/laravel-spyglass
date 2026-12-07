<?php

namespace Keepsuit\Spyglass\Support;

use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Spyglass;

/**
 * Signals that something stopped without producing any event: the scheduler heartbeat, the last run of
 * `spyglass:monitor`, and the age of the oldest pending job of each queue.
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
        $this->spyglass->connection()->table(Sources::GROUPS)->upsert(
            ['kind' => self::KIND, 'signature' => sha1('scheduler'), 'source_type' => '', 'source_hash' => '', 'last_seen_at' => Date::now('UTC')->format('Y-m-d H:i:s.v')],
            ['kind', 'signature', 'source_type', 'source_hash'],
            ['last_seen_at'],
        );
    }

    /**
     * Seconds since the last run of `spyglass:monitor`. Null when it never ran.
     */
    public function schedulerAge(): ?int
    {
        $last = $this->spyglass->connection()->table(Sources::GROUPS)
            ->where('kind', self::KIND)
            ->where('signature', sha1('scheduler'))
            ->value('last_seen_at');

        return $last === null ? null : max(0, (int) Date::parse($last, 'UTC')->diffInSeconds(Date::now('UTC')));
    }

    /**
     * The queues seen within the aggregates retention, with the age in seconds of their oldest pending job (0 without
     * one) and whether it waited longer than their `stuck_after`. `oldest_pending_seconds` and `stuck` are null when the
     * driver cannot report them. Empty when the queue module is disabled. On redis the age counts from the dispatch,
     * delay and releases included.
     *
     * @return list<array{connection: string, queue: string, pending: ?int, oldest_pending_seconds: ?int, stuck_after_seconds: int, stuck: ?bool}>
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

        return array_values(app(QueueQueries::class)->sizes($since)->map(fn (array $queue) => array_intersect_key($queue, $keys))->all());
    }
}
