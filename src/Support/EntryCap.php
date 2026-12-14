<?php

namespace Keepsuit\Spyglass\Support;

use Closure;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Keepsuit\Spyglass\Modules\Exceptions\Throttle;

/**
 * The entries a module stores: at most one a minute per key, and at most 100 per request, job, scheduled task or minute,
 * so distinct keys cannot flood the table either. Past the cap only keys already seen are counted, so the sources keep
 * exact counts and a bounded number of rows.
 *
 * @internal
 */
final class EntryCap
{
    private const int MAX_ENTRIES = 100;

    private int $stored = 0;

    /** @var array<string, true> keys counted since the cap restarted */
    private array $seen = [];

    /** Restarts the cap in processes that never start a new lifecycle. */
    private int $minute = 0;

    private Throttle $throttle;

    public function __construct()
    {
        $this->throttle = new Throttle;
    }

    /**
     * Call `$restart` whenever a worker or an Octane server starts a new lifecycle. Sync jobs belong to the dispatching one.
     */
    public static function onLifecycle(Closure $restart): void
    {
        Event::listen([JobProcessing::class, ScheduledTaskStarting::class, 'Laravel\Octane\Events\RequestReceived'], function (mixed $event = null) use ($restart) {
            if (! ($event instanceof JobProcessing && $event->job instanceof SyncJob)) {
                $restart();
            }
        });
    }

    public function restart(): void
    {
        $this->stored = 0;
        $this->seen = [];
    }

    /**
     * True to store an entry for `$key` and count it, false to only count it, null to drop it. Throttled through the
     * cache under `$prefix`: call it while Spyglass ignores, as the cache can log.
     */
    public function admit(string $prefix, string $key): ?bool
    {
        $this->tick();

        if ($this->stored >= self::MAX_ENTRIES) {
            return isset($this->seen[$key]) ? false : null;
        }

        $this->seen[$key] = true;

        if (! $this->throttle->acquire($prefix.sha1($key))) {
            return false;
        }

        $this->stored++;

        return true;
    }

    /**
     * True to store an entry, without the per-key throttle: only the cap per lifecycle or minute applies.
     */
    public function take(): bool
    {
        $this->tick();

        if ($this->stored >= self::MAX_ENTRIES) {
            return false;
        }

        $this->stored++;

        return true;
    }

    private function tick(): void
    {
        if (($minute = intdiv(Date::now()->getTimestamp(), 60)) !== $this->minute) {
            $this->minute = $minute;
            $this->restart();
        }
    }
}
