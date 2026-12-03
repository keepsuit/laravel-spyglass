<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class ExceptionCommand extends ReportCommand
{
    protected $signature = 'spyglass:exception {fingerprint} {--scope= : Totals and occurrences of this scope} {--limit=5 : Occurrences} {--full : Every stored frame of the trace} {--json}';

    protected $description = 'Show an exception group with its trace and latest occurrences';

    protected ?string $module = 'exceptions';

    protected string $title = 'Exception';

    protected function build(Reports $reports): array
    {
        $fingerprint = (string) $this->argument('fingerprint');

        return $reports->exception($fingerprint, $this->scope($this->option('scope')), $this->limit($this->option('limit')), (bool) $this->option('full'))
            ?? throw new InvalidArgumentException("No exception [{$fingerprint}].");
    }
}
