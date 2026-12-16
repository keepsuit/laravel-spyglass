<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallQueries;
use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallsModule;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;

/**
 * @internal
 */
class HttpCallsController extends Controller
{
    /** Failed calls of the call group listed on the page of one of them. */
    protected const int RECENT = 20;

    public function __construct(Spyglass $spyglass, protected HttpCallQueries $queries)
    {
        parent::__construct($spyglass);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        $rules = ['status' => 'regex:/^(\d{3}|connection)$/', 'host' => 'max:255', 'scope' => ''];

        $report = $this->agent($request, 'Failed HTTP calls', function (Reports $reports) use ($request, $rules) {
            $filters = $this->filters($request, $rules);

            return $reports->httpCalls($this->since($request), $filters['status'] ?? null, $filters['host'] ?? null, $filters['scope'] ?? null, $this->limit($request));
        });

        if ($report !== null) {
            return $report;
        }

        $filters = $this->filters($request, ['range' => 'in:'.implode(',', array_keys(self::HOURS)), ...$rules]);
        $range = $filters['range'] ?? '24h';
        $from = Buckets::start(self::HOURS[$range], Buckets::HOUR);
        $by = array_filter(['status' => $filters['status'] ?? null, 'host' => $filters['host'] ?? null, 'scope' => $filters['scope'] ?? null], fn ($value) => $value !== null);
        $calls = $this->queries->calls([...$by, 'from' => $from], page: $this->page($request));
        $rows = array_map(HttpCallsModule::row(...), $this->rows($calls->items()));

        return Widget::page('HTTP calls', [
            HttpCallsModule::chart($this->queries->hourly($from, $by), $from),
            Widget::table('calls', 'Failed calls', [
                Widget::field('called_at', 'Called at', 'datetime'),
                Widget::field('status', 'Status', 'tag', HttpCallsModule::tones($rows)),
                Widget::field('call', 'Call'),
                Widget::field('duration_ms', 'Duration', 'duration'),
                Widget::field('source_type', 'Source type'),
                Widget::field('source', 'Source'),
                Widget::field('scope_label', 'Scope'),
            ], $rows, $calls, link: 'http-calls/{id}', filters: ['range', 'status', 'host', 'scope'], note: HttpCallsModule::NOTE),
        ], [
            $this->rangeFilter($range),
            Widget::filter('status', 'Status', $filters['status'] ?? null, suggestions: $this->suggestions($this->queries->statuses())),
            Widget::filter('host', 'Host', $filters['host'] ?? null),
            Widget::filter('scope', 'Scope', $filters['scope'] ?? null, suggestions: $this->suggestions($this->queries->scopes(), scopes: true)),
        ]);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function show(Request $request, int $id): array|Response
    {
        $report = $this->agent($request, 'Failed HTTP call', fn (Reports $reports) => $reports->httpCall($id));

        if ($report !== null) {
            return $report;
        }

        $call = $this->queries->call($id);

        abort_if($call === null, 404);

        $call = HttpCallsModule::row($this->rows([$call])[0]);
        $exceptions = $this->spyglass->enabled('exceptions');
        $group = $exceptions && is_string($call['ref']) ? app(ExceptionQueries::class)->groupByRef($call['ref']) : null;
        $call['exception'] = $group === null ? null : $this->exceptionLink((string) data_get($group, 'class'), (string) data_get($group, 'fingerprint'));
        $recent = array_map(HttpCallsModule::row(...), $this->rows($this->queries->calls(['fingerprint' => (string) $call['fingerprint']], perPage: self::RECENT)->items()));

        return Widget::page("{$call['method']} {$call['host']} {$call['status']}", [
            Widget::details('call', 'Failed call', [
                Widget::field('called_at', 'Called at', 'datetime'),
                Widget::field('status', 'Status', 'tag', HttpCallsModule::tones([$call])),
                Widget::field('method', 'Method', 'code'),
                Widget::field('host', 'Host', 'code'),
                Widget::field('path', 'Path', 'code'),
                Widget::field('query', 'Query', 'code'),
                Widget::field('duration_ms', 'Duration', 'duration'),
                ...($exceptions ? [Widget::field('exception', 'Exception', 'link')] : []),
                Widget::field('source_type', 'Source type'),
                Widget::field('source', 'Source'),
                Widget::field('source_id', 'Source id'),
                Widget::field('scope_label', 'Scope'),
                Widget::field('context', 'Context', 'json'),
            ], $call, prompt: "http-calls/{$id}?format=agent-markdown"),
            $this->sources($this->queries->sources((string) $call['fingerprint'])),
            Widget::table('calls', 'Latest failed calls of the call group', [
                Widget::field('called_at', 'Called at', 'datetime'),
                Widget::field('call', 'Call'),
                Widget::field('duration_ms', 'Duration', 'duration'),
                Widget::field('source_type', 'Source type'),
                Widget::field('source', 'Source'),
                Widget::field('scope_label', 'Scope'),
            ], $recent, link: 'http-calls/{id}', note: HttpCallsModule::NOTE),
        ]);
    }
}
