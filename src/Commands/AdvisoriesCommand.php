<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Modules\Health\Advisories;
use Keepsuit\Spyglass\Spyglass;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class AdvisoriesCommand extends Command
{
    protected $signature = 'spyglass:advisories';

    protected $description = 'Refresh the security advisories of the installed packages from Packagist (scheduled daily)';

    public function handle(Spyglass $spyglass, Advisories $advisories): int
    {
        if (! Advisories::enabled()) {
            $this->components->error('Spyglass security advisories are disabled: enable Spyglass, the health module and its advisories.enabled option.');

            return self::FAILURE;
        }

        try {
            $found = $advisories->refresh();
        } catch (Throwable $e) {
            $spyglass->report('Spyglass could not refresh the security advisories', $e);
            $this->components->error('Could not refresh the security advisories: '.OutputFormatter::escape($e->getMessage()));

            return self::FAILURE;
        }

        foreach ($found as $advisory) {
            $this->components->twoColumnDetail(
                OutputFormatter::escape("{$advisory['package']} {$advisory['installed_version']}"),
                OutputFormatter::escape("{$advisory['advisory_id']} {$advisory['title']}"),
            );
        }

        $this->components->info(count($found) === 1 ? '1 security advisory.' : count($found).' security advisories.');

        return self::SUCCESS;
    }
}
