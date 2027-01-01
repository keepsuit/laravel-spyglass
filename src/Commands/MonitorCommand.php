<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Alerts\Monitor;
use Keepsuit\Spyglass\Alerts\ScheduledMonitor;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Throwable;

class MonitorCommand extends Command
{
    protected $signature = 'spyglass:monitor';

    protected $description = 'Record the Spyglass scheduler heartbeat and send the alerts (scheduled every minute by default)';

    public function handle(Spyglass $spyglass, Heartbeats $heartbeats, Monitor $monitor): int
    {
        // First: a failing alert must not stop the heartbeat, nor a failing heartbeat the alerts.
        try {
            $heartbeats->recordScheduler();
            $status = self::SUCCESS;
        } catch (Throwable $e) {
            $spyglass->report('Spyglass could not record the scheduler heartbeat', $e);
            $status = self::FAILURE;
        }

        $monitor->run(ScheduledMonitor::startedKeys());

        return $status;
    }
}
