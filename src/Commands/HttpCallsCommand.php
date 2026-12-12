<?php

namespace Keepsuit\Spyglass\Commands;

use InvalidArgumentException;
use Keepsuit\Spyglass\Agent\Reports;

class HttpCallsCommand extends ReportCommand
{
    protected $signature = 'spyglass:http-calls {id? : Show this failed call and its call group} {--since=24h} {--status= : A status, or connection} {--host=} {--scope=} {--limit=20} {--json}';

    protected $description = 'List the failed outgoing HTTP calls recorded by Spyglass, newest first, or show one';

    protected ?string $module = 'http-calls';

    protected string $title = 'Failed HTTP calls';

    protected function build(Reports $reports): array
    {
        if (($id = $this->argument('id')) !== null) {
            $this->title = 'Failed HTTP call';

            return (ctype_digit($id) ? $reports->httpCall((int) $id) : null) ?? throw new InvalidArgumentException("No failed HTTP call [{$id}].");
        }

        return $reports->httpCalls(
            $this->since($this->option('since')),
            $this->text($this->option('status')),
            $this->text($this->option('host')),
            $this->scope($this->option('scope')),
            $this->limit($this->option('limit')),
        );
    }

    protected function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
