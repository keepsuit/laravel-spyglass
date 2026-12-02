<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class JobsCommand extends ReportCommand
{
    protected $signature = 'spyglass:jobs {--failed : Failed jobs, the only listing} {--since=24h} {--scope=} {--limit=20} {--json}';

    protected $description = 'List failed jobs, newest first. Retry or delete them with queue:retry and queue:forget';

    protected ?string $module = 'queue';

    protected string $title = 'Failed jobs';

    protected function build(Reports $reports): array
    {
        // Required: a listing of other jobs may come later, without changing what this one means.
        if (! $this->option('failed')) {
            throw new InvalidArgumentException('Pass --failed: only failed jobs can be listed.');
        }

        return [
            ...$reports->failedJobs($this->since($this->option('since')), $this->scope($this->option('scope')), $this->limit($this->option('limit'))),
            'actions' => 'php artisan queue:retry <uuid> | php artisan queue:forget <uuid> | php artisan spyglass:exception <fingerprint>',
        ];
    }
}
