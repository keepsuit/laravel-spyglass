<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Alerts\Monitor;
use Keepsuit\Spyglass\Support\Heartbeats;

class MonitorCommand extends Command
{
    protected $signature = 'spyglass:monitor';

    protected $description = 'Record the Spyglass scheduler heartbeat and send the alerts (scheduled every minute)';

    public function handle(Heartbeats $heartbeats, Monitor $monitor): int
    {
        // First: a failing alert must not stop the heartbeat.
        $heartbeats->recordScheduler();
        $monitor->run();

        return self::SUCCESS;
    }
}
