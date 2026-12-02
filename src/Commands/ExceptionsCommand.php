<?php

namespace Keepsuit\Spyglass\Commands;

use Keepsuit\Spyglass\Agent\Reports;

class ExceptionsCommand extends ReportCommand
{
    protected $signature = 'spyglass:exceptions {--since=24h : Last seen since a duration (30m, 24h, 7d) or a date} {--scope=} {--open : Only unresolved} {--limit=20} {--json}';

    protected $description = 'List the exception groups recorded by Spyglass, last seen first';

    protected ?string $module = 'exceptions';

    protected string $title = 'Exceptions';

    protected function build(Reports $reports): array
    {
        return $reports->exceptions($this->since($this->option('since')), $this->scope($this->option('scope')), (bool) $this->option('open'), $this->limit($this->option('limit')));
    }
}
