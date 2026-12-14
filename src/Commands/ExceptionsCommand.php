<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class ExceptionsCommand extends ReportCommand
{
    protected $signature = 'spyglass:exceptions {fingerprint? : Show this exception group with its trace and latest occurrences} {--since=24h : Last seen since a duration (30m, 24h, 7d) or a date} {--scope= : Groups of this scope, or with a fingerprint its totals and occurrences in this scope} {--unresolved} {--limit= : Groups, default 20, or occurrences with a fingerprint, default 5} {--full : Every stored frame of the trace} {--json}';

    protected $description = 'List the exception groups recorded by Spyglass, last seen first, or show one';

    protected ?string $module = 'exceptions';

    protected string $title = 'Exceptions';

    protected function build(Reports $reports): array
    {
        $scope = $this->text($this->option('scope'));

        if (($fingerprint = $this->argument('fingerprint')) !== null) {
            $this->title = 'Exception';

            return $reports->exception($fingerprint, $scope, $this->limit($this->option('limit') ?? 5), (bool) $this->option('full'))
                ?? throw new InvalidArgumentException("No exception [{$fingerprint}].");
        }

        return $reports->exceptions($this->since($this->option('since')), $scope, (bool) $this->option('unresolved'), $this->limit($this->option('limit') ?? 20));
    }
}
