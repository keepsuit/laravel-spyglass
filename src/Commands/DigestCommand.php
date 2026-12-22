<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Alerts\Digest;
use Keepsuit\Spyglass\Spyglass;
use Throwable;

class DigestCommand extends Command
{
    protected $signature = 'spyglass:digest';

    protected $description = 'Mail the daily digest of the Spyglass alerts, when there is something to report (scheduled daily)';

    public function handle(Spyglass $spyglass, Digest $digest): int
    {
        try {
            $this->components->info($digest->send() ? 'Digest sent.' : 'Nothing to report, or no mail route: no digest sent.');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $spyglass->report('Spyglass could not send the alerts digest', $e);

            return self::FAILURE;
        }
    }
}
