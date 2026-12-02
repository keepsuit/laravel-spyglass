<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Spyglass;

class ForgetCommand extends Command
{
    protected $signature = 'spyglass:forget {uuid}';

    protected $description = 'Delete a failed job and update the Spyglass index, as the dashboard does';

    public function handle(Spyglass $spyglass, QueueQueries $queries): int
    {
        return RetryCommand::report($this, $spyglass, fn (string $uuid) => $queries->forget($uuid), 'Deleted.');
    }
}
