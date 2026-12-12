<?php

namespace Keepsuit\Spyglass\Commands;

use Keepsuit\Spyglass\Agent\Reports;

class HealthCommand extends ReportCommand
{
    protected $signature = 'spyglass:health {--json}';

    protected $description = 'Run the Spyglass health checks and list the stored security advisories';

    protected ?string $module = 'health';

    protected string $title = 'Health';

    protected function build(Reports $reports): array
    {
        return $reports->health();
    }
}
