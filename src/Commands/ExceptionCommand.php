<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class ExceptionCommand extends ReportCommand
{
    protected $signature = 'spyglass:exception {id : The fingerprint} {--json}';

    protected $description = 'Show an exception group with its trace and latest occurrences';

    protected ?string $module = 'exceptions';

    protected string $title = 'Exception';

    protected function build(Reports $reports): array
    {
        return $reports->exception((string) $this->argument('id')) ?? throw new InvalidArgumentException("No exception [{$this->argument('id')}].");
    }
}
