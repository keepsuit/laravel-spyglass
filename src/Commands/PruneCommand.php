<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Spyglass;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class PruneCommand extends Command
{
    protected $signature = 'spyglass:prune';

    protected $description = 'Delete Spyglass entries older than the configured retention';

    public function handle(Spyglass $spyglass): int
    {
        $failed = false;

        // One failing module, such as a missing table, must not stop the others from being pruned.
        foreach ($spyglass->modules() as $name => $module) {
            try {
                $this->prune($spyglass, $module);
            } catch (Throwable $e) {
                $failed = true;
                $spyglass->report("Spyglass failed to prune [{$name}]", $e);
                $this->components->twoColumnDetail($name, '<fg=red>failed: '.OutputFormatter::escape($e->getMessage()).'</>');
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    protected function prune(Spyglass $spyglass, Module $module): void
    {
        foreach ($module->prunable() as $table => $rule) {
            ['column' => $column, 'retention' => $retention] = $rule;
            $days = $module::config("retention.{$retention}");

            if (! is_numeric($days)) {
                continue;
            }

            $query = $spyglass->connection()->table($table)
                ->when($rule['kind'] ?? null, fn ($query, string $kind) => $query->where('kind', $kind))
                ->where($column, '<', now('UTC')->subDays((int) $days))
                ->limit(1000);

            // Short batches keep locks and the transaction log small on large tables.
            $deleted = 0;

            do {
                $deleted += $batch = $query->delete();
            } while ($batch === 1000);

            $this->components->twoColumnDetail(isset($rule['kind']) ? "{$table} ({$rule['kind']})" : $table, "{$deleted} deleted");
        }

        foreach ($module->prune() as $table => $outcome) {
            $this->components->twoColumnDetail($table, is_int($outcome) ? "{$outcome} deleted" : $outcome);
        }
    }
}
