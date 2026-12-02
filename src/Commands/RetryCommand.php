<?php

namespace Keepsuit\Spyglass\Commands;

use Illuminate\Console\Command;
use Keepsuit\Spyglass\Modules\Queue\Outcome;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Spyglass;

class RetryCommand extends Command
{
    protected $signature = 'spyglass:retry {uuid}';

    protected $description = 'Retry a failed job and update the Spyglass index, as the dashboard does';

    public function handle(Spyglass $spyglass, QueueQueries $queries): int
    {
        return self::report($this, $spyglass, fn (string $uuid) => $queries->retry($uuid), 'Retried.');
    }

    /**
     * @param  \Closure(string): Outcome  $action
     */
    public static function report(Command $command, Spyglass $spyglass, \Closure $action, string $done): int
    {
        if (! $spyglass->enabled('queue')) {
            $command->components->error('The Spyglass queue module is disabled.');

            return self::FAILURE;
        }

        $outcome = $action((string) $command->argument('uuid'));

        if ($outcome !== Outcome::Done) {
            $command->components->error((string) $outcome->message());

            return self::FAILURE;
        }

        $command->components->info($done);

        return self::SUCCESS;
    }
}
