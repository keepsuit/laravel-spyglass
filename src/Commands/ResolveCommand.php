<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Spyglass;

class ResolveCommand extends Command
{
    protected $signature = 'spyglass:resolve {fingerprint} {--reopen}';

    protected $description = 'Resolve an exception group in every scope, or reopen it. A newer occurrence reopens it';

    public function handle(Spyglass $spyglass, ExceptionQueries $queries): int
    {
        if (! $spyglass->enabled('exceptions')) {
            $this->components->error('The Spyglass exceptions module is disabled.');

            return self::FAILURE;
        }

        $fingerprint = (string) $this->argument('fingerprint');

        if ($queries->group($fingerprint) === null) {
            $this->components->error("No exception [{$fingerprint}].");

            return self::FAILURE;
        }

        // Idempotent.
        $this->option('reopen') ? $queries->unresolve($fingerprint) : $queries->resolve($fingerprint);
        $this->components->info($this->option('reopen') ? 'Reopened.' : 'Resolved.');

        return self::SUCCESS;
    }
}
