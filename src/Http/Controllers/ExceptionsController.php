<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionsModule;
use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallQueries;
use Keepsuit\Spyglass\Modules\RequestTraces\RequestTraceQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;

/**
 * @internal
 */
class ExceptionsController extends Controller
{
    public const array TONES = ['unresolved' => 'error', 'resolved' => 'ok'];

    public const array ONGOING = ['ongoing' => 'error'];

    public const string SCOPED_NOTE = 'Count, last seen and message come from the occurrences kept in this scope, at most one a minute per exception and only within retention: the count is approximate. Status, resolve and reopen apply to every scope.';

    public function __construct(Spyglass $spyglass, protected ExceptionQueries $queries)
    {
        parent::__construct($spyglass);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        if (($report = $this->agent($request, 'Exceptions', fn (Reports $reports) => $reports->exceptions($this->since($request), $this->scope($request), $request->boolean('unresolved'), $this->limit($request)))) !== null) {
            return $report;
        }

        $filters = $this->filters($request, ['range' => 'in:'.implode(',', array_keys(self::HOURS)), 'status' => 'in:unresolved,resolved', 'class' => '', 'scope' => '']);
        $range = $filters['range'] ?? '24h';
        $groups = $this->queries->groups(array_filter([
            'status' => match ($filters['status'] ?? null) {
                'resolved' => 'resolved',
                'unresolved' => 'unresolved',
                default => null,
            },
            'class' => $filters['class'] ?? null,
            'scope' => $filters['scope'] ?? null,
        ], fn ($value) => $value !== null), page: $this->page($request), sort: $this->sort($request, 'groups', ['count', 'last_seen_at']));

        return Widget::page('Exceptions', [
            ExceptionsModule::chart($this->queries->hourly($from = Buckets::start(self::HOURS[$range], Buckets::HOUR), array_intersect_key($filters, array_flip(['class', 'scope']))), $from),
            Widget::table('groups', 'Exceptions', [
                Widget::field('class', 'Class'),
                Widget::field('message', 'Message'),
                Widget::field('location', 'Location', 'code'),
                Widget::field('count', 'Count', 'number', sortable: true),
                Widget::field('last_seen_at', 'Last seen at', 'datetime', sortable: true),
                Widget::field('status', 'Status', 'status', self::TONES),
                Widget::field('ongoing', 'Ongoing', 'status', self::ONGOING),
            ], array_map(ExceptionsModule::row(...), $this->rows($groups->items())), $groups, link: 'exceptions/{fingerprint}'.self::scopeQuery($filters['scope'] ?? null),
                filters: ['status', 'class', 'scope'], note: isset($filters['scope']) ? self::SCOPED_NOTE : null),
        ], [
            $this->rangeFilter($range),
            Widget::filter('status', 'Status', $filters['status'] ?? null, ['unresolved' => 'Unresolved', 'resolved' => 'Resolved']),
            Widget::filter('class', 'Class', $filters['class'] ?? null, suggestions: $this->suggestions($this->queries->classes())),
            Widget::filter('scope', 'Scope', $filters['scope'] ?? null, suggestions: $this->suggestions($this->queries->scopes(), scopes: true)),
        ]);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function show(Request $request, string $fingerprint): array|Response
    {
        if (($report = $this->agent($request, 'Exception', fn (Reports $reports) => $reports->exception($fingerprint, $this->scope($request), $this->limit($request, Reports::OCCURRENCES)))) !== null) {
            return $report;
        }

        $page = $this->page($request);
        $scope = $this->scope($request);
        $group = $this->queries->group($fingerprint, $scope);

        abort_if($group === null, 404);

        $group = [
            ...ExceptionsModule::row((array) $group),
            'ongoing' => (bool) data_get($group, 'ongoing'),
            'active_minutes' => $this->queries->activeMinutes([$fingerprint], $scope)[$fingerprint].'/60',
        ];
        $occurrences = $this->queries->occurrences($fingerprint, page: $page, scope: $scope);
        [$traces, $calls] = [$this->spyglass->enabled('request-traces'), $this->spyglass->enabled('http-calls')];
        $rows = $this->rows($occurrences->items());
        $rows = $traces ? $this->withRequestTraces($rows) : $rows;
        $rows = $calls ? $this->withFailedCalls($rows) : $rows;
        $everyScope = $scope === null ? '' : ' in every scope';

        return Widget::page($group['class'], [
            Widget::details('group', 'Exception', [
                Widget::field('class', 'Class', 'code'),
                Widget::field('message', 'Message'),
                Widget::field('location', 'Location', 'code'),
                Widget::field('count', 'Count', 'number'),
                Widget::field('status', 'Status', 'status', self::TONES),
                Widget::field('ongoing', 'Ongoing', 'boolean'),
                Widget::field('interval', 'Average interval'),
                Widget::field('active_minutes', 'Minutes with occurrences, last hour'),
                Widget::field('first_seen_at', 'First seen at', 'datetime'),
                Widget::field('last_seen_at', 'Last seen at', 'datetime'),
                Widget::field('resolved_at', 'Resolved at', 'datetime'),
            ], $group, [
                $group['status'] === 'resolved'
                    ? Widget::action('reopen', "Reopen{$everyScope}", "exceptions/{$fingerprint}/reopen")
                    : Widget::action('resolve', "Resolve{$everyScope}", "exceptions/{$fingerprint}/resolve"),
            ], note: $scope === null ? null : self::SCOPED_NOTE, filters: ['scope'],
                prompt: 'exceptions/'.rawurlencode($fingerprint).'?'.http_build_query(['scope' => $scope, 'format' => 'agent-markdown'])),
            $this->sources($this->queries->sources($fingerprint)),
            Widget::table('occurrences', 'Occurrences', [
                Widget::field('occurred_at', 'Occurred at', 'datetime'),
                Widget::field('message', 'Message'),
                Widget::field('cause_class', 'Cause', 'code'),
                Widget::field('cause_message', 'Cause message'),
                Widget::field('source_type', 'Source type'),
                Widget::field('source', 'Source'),
                Widget::field('user_id', 'User'),
                Widget::field('scope_label', 'Scope'),
                ...($traces ? [Widget::field('request_trace', 'Request trace', 'link')] : []),
                ...($calls ? [Widget::field('failed_call', 'Failed call', 'link')] : []),
            ], $rows, $occurrences, filters: ['scope'], expand: [
                Widget::field('context', 'Context', 'json'),
                Widget::field('trace', 'Trace', 'json'),
            ]),
        ], [
            Widget::filter('scope', 'Scope', $scope, suggestions: $this->suggestions($this->queries->scopes(), scopes: true)),
        ]);
    }

    /**
     * Occurrences of a request with a request trace link to it.
     *
     * @param  list<array<string, mixed>>  $occurrences
     * @return list<array<string, mixed>>
     */
    protected function withRequestTraces(array $occurrences): array
    {
        $requests = array_values(array_filter(array_map(fn (array $row) => $row['source_type'] === 'request' ? $row['source_id'] : null, $occurrences), is_string(...)));
        $traced = array_flip(app(RequestTraceQueries::class)->traced($requests));

        return array_map(fn (array $row) => [
            ...$row,
            'request_trace' => isset($traced[$row['source_id']]) ? Widget::link('View request trace', "request-traces/{$row['source_id']}") : null,
        ], $occurrences);
    }

    /**
     * Occurrences thrown for a stored failed call link to it.
     *
     * @param  list<array<string, mixed>>  $occurrences
     * @return list<array<string, mixed>>
     */
    protected function withFailedCalls(array $occurrences): array
    {
        $calls = app(HttpCallQueries::class)->idsByRef(array_values(array_filter(array_column($occurrences, 'ref'), is_string(...))));

        return array_map(fn (array $row) => [
            ...$row,
            'failed_call' => isset($calls[$row['ref'] ?? '']) ? Widget::link('View failed call', "http-calls/{$calls[$row['ref']]}") : null,
        ], $occurrences);
    }

    protected static function scopeQuery(?string $scope): string
    {
        return $scope === null ? '' : '?scope='.rawurlencode($scope);
    }

    public function resolve(string $fingerprint): Response
    {
        return $this->setResolved($fingerprint, true);
    }

    public function reopen(string $fingerprint): Response
    {
        return $this->setResolved($fingerprint, false);
    }

    /**
     * Idempotent: a group already in that state is left as it is.
     */
    protected function setResolved(string $fingerprint, bool $resolved): Response
    {
        abort_if($this->queries->group($fingerprint) === null, 404);

        $resolved ? $this->queries->resolve($fingerprint) : $this->queries->unresolve($fingerprint);

        return response()->noContent();
    }
}
