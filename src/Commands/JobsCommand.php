<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class JobsCommand extends ReportCommand
{
    protected $signature = 'spyglass:jobs {uuid? : Show this failed job} {--failed : List the failed jobs} {--since=24h} {--scope=} {--limit=20} {--json}';

    protected $description = 'List failed jobs, newest first, or show one. Retry or delete them with spyglass:retry and spyglass:forget';

    protected ?string $module = 'queue';

    protected string $title = 'Failed jobs';

    protected function build(Reports $reports): array
    {
        if (is_string($uuid = $this->argument('uuid'))) {
            $this->title = 'Failed job';

            return $reports->failedJob($uuid) ?? throw new InvalidArgumentException("No failed job [{$uuid}].");
        }

        if (! $this->option('failed')) {
            throw new InvalidArgumentException('Pass --failed to list the failed jobs, or a uuid to show one.');
        }

        return $reports->failedJobs($this->since($this->option('since')), $this->scope($this->option('scope')), $this->limit($this->option('limit')));
    }
}
