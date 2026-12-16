<?php

namespace Keepsuit\Spyglass\Support;

use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Spyglass;

/**
 * The scheduler heartbeat, the last evaluation of the alerts and the last successful refresh of the advisories:
 * something that stops produces no event. The queue heartbeats are `QueueQueries::heartbeats()`.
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

    public function recordAdvisories(): void
    {
        $this->record('advisories');
    }

    /**
     * Seconds since the advisories were last refreshed successfully. Null when never.
     */
    public function advisoriesAge(): ?int
    {
        return $this->age('advisories');
    }

    protected function record(string $name): void
    {
        $this->spyglass->connection()->table(Sources::GROUPS)->upsert(
            ['kind' => self::KIND, 'fingerprint' => sha1($name), 'source_type' => '', 'source_hash' => '', 'last_seen_at' => Spyglass::stamp(Date::now())],
            ['kind', 'fingerprint', 'source_type', 'source_hash'],
            ['last_seen_at'],
        );
    }

    protected function age(string $name): ?int
    {
        $last = $this->spyglass->connection()->table(Sources::GROUPS)
            ->where('kind', self::KIND)
            ->where('fingerprint', sha1($name))
            ->value('last_seen_at');

        return $last === null ? null : max(0, (int) Date::parse($last, 'UTC')->diffInSeconds(Date::now('UTC')));
    }
}
