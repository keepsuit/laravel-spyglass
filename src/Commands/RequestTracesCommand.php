<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class RequestTracesCommand extends ReportCommand
{
    protected $signature = 'spyglass:request-traces {uuid? : Show this request trace and its timeline} {--since=24h} {--scope=} {--limit=20} {--json}';

    protected $description = 'List the request traces kept by Spyglass, newest first, or show one';

    protected ?string $module = 'request-traces';

    protected string $title = 'Request traces';

    protected function build(Reports $reports): array
    {
        if (($uuid = $this->argument('uuid')) !== null) {
            $this->title = 'Request trace';

            return $reports->requestTrace($uuid) ?? throw new InvalidArgumentException("No request trace [{$uuid}].");
        }

        return $reports->requestTraces($this->since($this->option('since')), $this->text($this->option('scope')), $this->limit($this->option('limit')));
    }
}
