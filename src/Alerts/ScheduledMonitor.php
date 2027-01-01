<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Console\Application;
use Illuminate\Support\Env;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The monitor as the package schedules it, in the process of `schedule:run`: a process of its own would boot the
 * application every minute. Only what would hold the scheduler gets one: the alerts to send, and the conditions past the
 * time budget.
 *
 * @internal
 */
class ScheduledMonitor
{
    /** Environment variable telling the started process how many keys of each condition already started failing. */
    protected const string STARTED_KEYS = 'SPYGLASS_MONITOR_STARTED_KEYS';

    protected bool $due = false;

    public function __construct(protected Spyglass $spyglass, protected Heartbeats $heartbeats, protected Monitor $monitor) {}

    public function heartbeat(): void
    {
        // A command that calls `schedule:run` in a loop fires no `CommandFinished` for it.
        $this->evaluate();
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
            $startedKeys = $this->monitor->prepare();

            if ($startedKeys !== null) {
                $this->startProcess($startedKeys);
            }
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not start the process that sends the alerts', $e);
        }
    }

    /**
     * In the process `startProcess()` started, empty in any other.
     *
     * @return array<string, int>
     */
    public static function startedKeys(): array
    {
        return array_filter((array) json_decode((string) Env::get(self::STARTED_KEYS), true), is_int(...));
    }

    /**
     * Not through the schedule, whose background tasks boot the application once more to report their end.
     *
     * @param  array<string, int>  $startedKeys
     */
    protected function startProcess(array $startedKeys): void
    {
        $process = Process::fromShellCommandline(Application::formatCommandString('spyglass:monitor'), base_path(), [
            self::STARTED_KEYS => json_encode($startedKeys),
        ]);
        $process->disableOutput();
        // Otherwise Symfony kills the process when this one ends.
        $process->setOptions(['create_new_console' => true]);
        $process->start();
    }
}
