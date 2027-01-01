<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Console\Application;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Process;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Throwable;

/**
 * The monitor as the package schedules it, in the process of `schedule:run`: a process of its own would boot the
 * application every minute. Only the alerts to send get one, as sending can take minutes.
 *
 * @internal
 */
class ScheduledMonitor
{
    /** Environment variable telling the started process how many keys of each condition already started failing. */
    protected const string STARTED = 'SPYGLASS_MONITOR_STARTED';

    protected bool $due = false;

    public function __construct(protected Spyglass $spyglass, protected Heartbeats $heartbeats, protected Monitor $monitor) {}

    /**
     * The scheduled task.
     */
    public function heartbeat(): void
    {
        $this->due = true;

        try {
            $this->heartbeats->recordScheduler();
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not record the scheduler heartbeat', $e);
        }
    }

    /**
     * Once the due tasks ran: a slow condition must not delay them.
     */
    public function evaluate(): void
    {
        if (! $this->due) {
            return;
        }

        $this->due = false;

        try {
            $started = $this->monitor->prepare();

            if ($started !== null) {
                $this->start($started);
            }
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not start the process that sends the alerts', $e);
        }
    }

    /**
     * In the process `start()` started, empty in any other.
     *
     * @return array<string, int>
     */
    public static function started(): array
    {
        return array_filter((array) json_decode((string) Env::get(self::STARTED), true), is_int(...));
    }

    /**
     * Not through the schedule, whose background tasks boot the application once more to report their end.
     *
     * @param  array<string, int>  $started
     */
    protected function start(array $started): void
    {
        $command = Application::formatCommandString('spyglass:monitor');

        Process::path(base_path())
            ->env([self::STARTED => (string) json_encode((object) $started)])
            ->run(windows_os() ? "start /b cmd /c \"{$command} > NUL 2>&1\"" : "{$command} > /dev/null 2>&1 &")
            ->throw();
    }
}
