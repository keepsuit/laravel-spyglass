<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class LogsCommand extends ReportCommand
{
    protected $signature = 'spyglass:logs {--level=warning : This level and above} {--since=24h} {--scope=} {--limit=20} {--json}';

    protected $description = 'List the log entries recorded by Spyglass, newest first';

    protected ?string $module = 'logs';

    protected string $title = 'Logs';

    protected function build(Reports $reports): array
    {
        $level = $this->option('level');

        if (! in_array($level, Reports::LEVELS, true)) {
            throw new InvalidArgumentException('Invalid --level: use one of '.implode(', ', Reports::LEVELS).'.');
        }

        return $reports->logs($this->since($this->option('since')), $level, $this->scope($this->option('scope')), $this->limit($this->option('limit')));
    }
}
