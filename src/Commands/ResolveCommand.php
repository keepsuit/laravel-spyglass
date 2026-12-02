<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Spyglass;

class ResolveCommand extends Command
{
    protected $signature = 'spyglass:resolve {id : The fingerprint} {--reopen}';

    protected $description = 'Resolve an exception group in every scope, or reopen it. A newer occurrence reopens it';

    public function handle(Spyglass $spyglass, ExceptionQueries $queries): int
    {
        if (! isset($spyglass->moduleClasses()['exceptions'])) {
            $this->components->error('The Spyglass exceptions module is disabled.');

            return self::FAILURE;
        }

        $id = (string) $this->argument('id');

        if ($queries->group($id) === null) {
            $this->components->error("No exception [{$id}].");

            return self::FAILURE;
        }

        // Idempotent, as in the dashboard.
        $this->option('reopen') ? $queries->unresolve($id) : $queries->resolve($id);
        $this->components->info($this->option('reopen') ? 'Reopened.' : 'Resolved.');

        return self::SUCCESS;
    }
}
