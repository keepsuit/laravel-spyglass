<?php

namespace Keepsuit\Spyglass\Commands;

use Keepsuit\Spyglass\Agent\Reports;

class StatusCommand extends ReportCommand
{
    protected $signature = 'spyglass:status {--since=24h} {--json}';

    protected $description = 'Summarize what needs attention in each Spyglass module';

    protected string $title = 'Spyglass status';

    protected function build(Reports $reports): array
    {
        return $reports->status($this->since($this->option('since')));
    }
}
