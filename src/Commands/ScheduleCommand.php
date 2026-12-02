<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class ScheduleCommand extends ReportCommand
{
    protected $signature = 'spyglass:schedule {task? : Show this task, by key} {--failed : Only tasks whose last run failed or was interrupted, or that missed a run} {--limit=20} {--json}';

    protected $description = 'List the scheduled tasks, or show one with its last failed run';

    protected ?string $module = 'schedule';

    protected string $title = 'Scheduled tasks';

    protected function build(Reports $reports): array
    {
        if (is_string($key = $this->argument('task'))) {
            $this->title = 'Scheduled task';

            return $reports->scheduledTask($key) ?? throw new InvalidArgumentException("No scheduled task [{$key}].");
        }

        return $reports->schedule((bool) $this->option('failed'), $this->limit($this->option('limit')));
    }
}
