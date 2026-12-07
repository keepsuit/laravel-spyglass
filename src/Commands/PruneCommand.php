<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Spyglass;
use Symfony\Component\Console\Formatter\OutputFormatter;

class PruneCommand extends Command
{
    protected $signature = 'spyglass:prune';

    protected $description = 'Delete Spyglass entries older than the configured retention';

    public function handle(Spyglass $spyglass, Modules $modules): int
    {
        // One failing module, such as a missing table, does not stop the others from being pruned.
        $failures = $modules->prune(fn (string $table, string $outcome) => $this->components->twoColumnDetail($table, $outcome));

        foreach ($failures as $name => $e) {
            $spyglass->report("Spyglass failed to prune [{$name}]", $e);
            $this->components->twoColumnDetail($name, '<fg=red>failed: '.OutputFormatter::escape($e->getMessage()).'</>');
        }

        return $failures === [] ? self::SUCCESS : self::FAILURE;
    }
}
