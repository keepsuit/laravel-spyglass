<?php

namespace Keepsuit\Spyglass\Support;

use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Spyglass;

/**
 * Signals that something stopped without producing any event: the scheduler heartbeat, the last run of
 * `spyglass:monitor`, and the last evaluation of the alerts. The queue heartbeats are `QueueQueries::heartbeats()`.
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
}
