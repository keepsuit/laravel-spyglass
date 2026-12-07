<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Support\Heartbeats;

class MonitorCommand extends Command
{
    protected $signature = 'spyglass:monitor';

    protected $description = 'Record the Spyglass scheduler heartbeat (scheduled every minute)';

    public function handle(Heartbeats $heartbeats): int
    {
        $heartbeats->recordScheduler();

        return self::SUCCESS;
    }
}
