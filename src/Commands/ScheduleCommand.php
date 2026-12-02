<?php

namespace Keepsuit\Spyglass\Commands;

use Keepsuit\Spyglass\Agent\Reports;

class ScheduleCommand extends ReportCommand
{
    protected $signature = 'spyglass:schedule {--failed : Only tasks whose last run failed or was interrupted, or that missed a run} {--limit=20} {--json}';

    protected $description = 'List the scheduled tasks with their latest run';

    protected ?string $module = 'schedule';

    protected string $title = 'Scheduled tasks';

    protected function build(Reports $reports): array
    {
        return $reports->schedule((bool) $this->option('failed'), $this->limit($this->option('limit')));
    }
}
