<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\RequestTraces\RequestTraceQueries;
use Keepsuit\Spyglass\Modules\RequestTraces\RequestTracesModule;
use Keepsuit\Spyglass\Modules\RequestTraces\TraceRules;
use Keepsuit\Spyglass\Spyglass;
use stdClass;

/**
 * @internal
 */
class RequestTracesController extends Controller
{

    public const string RULE_NOTE = 'Traces the requests whose route name, or path or route URI (starting with `/`), matches the pattern; `*` matches any part. User and scope are checked once the request ends. The rule stops after its minutes or its request traces.';

    public function __construct(Spyglass $spyglass, protected TraceRules $rules, protected RequestTraceQueries $queries)
    {
        parent::__construct($spyglass);
    }

    public const array RULE_TONES = ['active' => 'ok', 'expired' => 'info', 'full' => 'info'];

    public const array TYPES = ['query' => 'Query', 'log' => 'Log', 'exception' => 'Exception', 'http' => 'HTTP call', 'mail' => 'Mail', 'job' => 'Queued job'];

    /** The module of each kind of entry, whose page shows it, and its label. */
    protected const array ENTRY_PAGES = [
        'exception' => ['exceptions', 'Occurrence'],
        'log' => ['logs', 'Log entry'],
        'http-calls' => ['http-calls', 'Failed call'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function index(Request $request): array|Response
    {
        $report = $this->agent($request, 'Request traces', fn (Reports $reports) => $reports->requestTraces($this->since($request), $this->scope($request), $this->limit($request)));

        if ($report !== null) {
            return $report;
        }

        $traces = $this->queries->traces(page: $this->page($request));
        $rows = $this->rows(array_map(fn (array $trace) => [
            ...$trace,
            'rule' => $trace['rule'] ?? RequestTracesModule::TRACE_WHEN,
            'events' => $trace['dropped'] ? "{$trace['events']} (+{$trace['dropped']} dropped)" : $trace['events'],
        ], array_map(RequestTraceQueries::row(...), $traces->items())));

        return Widget::page('Request traces', array_values(array_filter([
            Widget::table('traces', 'Request traces', [
                Widget::field('recorded_at', 'Recorded at', 'datetime'),
                Widget::field('request', 'Request'),
                Widget::field('route', 'Route'),
                Widget::field('status', 'Status', 'tag', self::statusTones(array_column($rows, 'status'))),
                Widget::field('duration_ms', 'Duration', 'duration'),
                Widget::field('user_id', 'User'),
                Widget::field('scope_label', 'Scope'),
                Widget::field('events', 'Events', 'number'),
                Widget::field('rule', 'Rule', 'code'),
            ], $rows, $traces, link: 'request-traces/{uuid}', empty: RequestTracesModule::rules() ? 'No request traces kept: add a trace rule below.' : 'No request traces kept: Spyglass::traceWhen() chooses the requests to trace.', note: $this->note()),
            RequestTracesModule::rules() ? Widget::table('rules', 'Trace rules', self::RULE_FIELDS, $this->ruleRows($this->queries->rules()),
                link: 'request-traces/rules/{id}', actions: [Widget::action('delete', 'Delete', 'request-traces/rules/{id}/delete')], empty: 'No trace rules.') : null,
            RequestTracesModule::rules() ? Widget::form('new_rule', 'New trace rule', [
                ['key' => 'pattern', 'label' => 'Pattern', 'type' => 'text', 'placeholder' => '/orders/* or orders.show'],
                ['key' => 'user_id', 'label' => 'User', 'type' => 'text', 'placeholder' => 'Any user'],
                ['key' => 'scope', 'label' => 'Scope', 'type' => 'text', 'placeholder' => 'Any scope'],
                ['key' => 'minutes', 'label' => 'Minutes', 'type' => 'number', 'placeholder' => '60'],
                ['key' => 'max_traces', 'label' => 'Request traces', 'type' => 'number', 'placeholder' => '50'],
            ], 'request-traces/rules', 'Add rule', note: self::RULE_NOTE) : null,
        ])));
    }

    /**
     * @return array<string, mixed>
     */
    public function showRule(string $id): array
    {
        $this->abortWithoutRules();
        $rule = ctype_digit($id) ? $this->queries->rule((int) $id) : null;

        abort_if($rule === null, 404);

        return Widget::page("Trace rule {$rule['pattern']}", [
            Widget::details('rule', 'Trace rule', self::RULE_FIELDS, $this->ruleRows([$rule])[0], [Widget::action('delete', 'Delete', "request-traces/rules/{$id}/delete")], note: self::RULE_NOTE),
            Widget::form('edit_rule', 'Edit trace rule', [
                ['key' => 'pattern', 'label' => 'Pattern', 'type' => 'text', 'value' => $rule['pattern']],
                ['key' => 'user_id', 'label' => 'User', 'type' => 'text', 'placeholder' => 'Any user', 'value' => $rule['user_id']],
                ['key' => 'scope', 'label' => 'Scope', 'type' => 'text', 'placeholder' => 'Any scope', 'value' => $rule['scope']],
                ['key' => 'minutes', 'label' => 'Minutes from now', 'type' => 'number', 'placeholder' => 'Keep the expiry', 'value' => null],
                ['key' => 'max_traces', 'label' => 'Request traces', 'type' => 'number', 'value' => (int) $rule['max_traces']],
            ], "request-traces/rules/{$id}", 'Save rule', note: 'An empty user or scope matches any. The count of kept request traces stays.'),
        ]);
    }

    public const array RULE_FIELDS = [
        ['key' => 'pattern', 'label' => 'Pattern', 'type' => 'code'],
        ['key' => 'user_id', 'label' => 'User', 'type' => 'text'],
        ['key' => 'scope_label', 'label' => 'Scope', 'type' => 'text'],
        ['key' => 'traces', 'label' => 'Request traces', 'type' => 'text'],
        ['key' => 'expires_at', 'label' => 'Expires at', 'type' => 'datetime'],
        ['key' => 'status', 'label' => 'Status', 'type' => 'status', 'tones' => self::RULE_TONES],
    ];

    /**
     * @param  list<array<string, mixed>>  $rules
     * @return list<array<string, mixed>>
     */
    protected function ruleRows(array $rules): array
    {
        return $this->rows(array_map(fn (array $rule) => [...$rule, 'traces' => "{$rule['traces_count']} of {$rule['max_traces']}"], $rules));
    }

    protected function abortWithoutRules(): void
    {
        abort_unless(RequestTracesModule::rules(), 404, 'Trace rules are off.');
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Request $request, string $uuid): array|Response
    {
        if (($report = $this->agent($request, 'Request trace', fn (Reports $reports) => $reports->requestTrace($uuid))) !== null) {
            return $report;
        }

        $trace = $this->queries->trace($uuid);

        abort_if($trace === null, 404);

        $trace = $this->rows([$trace])[0];
        $exceptions = $this->spyglass->enabled('exceptions');
        $timeline = array_map(fn (array $event) => [
            'at' => $event['at'] ?? null,
            'type' => $event['type'] ?? null,
            'text' => Widget::link((string) ($event['text'] ?? ''), $exceptions && is_string($event['fingerprint'] ?? null) ? "exceptions/{$event['fingerprint']}" : null),
            'duration_ms' => $event['duration_ms'] ?? null,
            'detail' => array_diff_key($event, array_flip(['at', 'type', 'text', 'duration_ms', 'fingerprint'])) ?: null,
        ], is_array($trace['timeline'] ?? null) ? $trace['timeline'] : []);

        return Widget::page((string) $trace['request'], [
            Widget::details('trace', 'Request trace', [
                Widget::field('recorded_at', 'Recorded at', 'datetime'),
                Widget::field('request', 'Request', 'code'),
                Widget::field('route', 'Route'),
                Widget::field('route_name', 'Route name', 'code'),
                Widget::field('status', 'Status', 'tag', self::statusTones([$trace['status']])),
                Widget::field('duration_ms', 'Duration', 'duration'),
                Widget::field('user_id', 'User'),
                Widget::field('scope_label', 'Scope'),
                Widget::field('rule', 'Rule', 'code'),
                Widget::field('dropped', 'Events dropped', 'number'),
                Widget::field('headers', 'Headers', 'json'),
                Widget::field('body', 'Body', 'json'),
                Widget::field('context', 'Context', 'json'),
            ], [...$trace, 'rule' => $trace['rule'] ?? RequestTracesModule::TRACE_WHEN], note: $this->note(), prompt: 'request-traces/'.rawurlencode($uuid).'?format=agent-markdown'),
            Widget::table('timeline', 'Timeline', [
                Widget::field('at', 'At (ms)', 'number'),
                Widget::field('type', 'Type', 'tag'),
                Widget::field('text', 'Event', 'link'),
                Widget::field('duration_ms', 'Duration (ms)', 'number'),
            ], array_map(fn (array $event) => [...$event, 'type' => self::TYPES[$event['type']] ?? $event['type']], $timeline),
                expand: [Widget::field('detail', 'Detail', 'json')], empty: 'No trace events recorded.'),
            Widget::table('entries', 'Entries recorded during the request', [
                Widget::field('recorded_at', 'Recorded at', 'datetime'),
                Widget::field('kind', 'Kind'),
                Widget::field('entry', 'Entry', 'link'),
            ], array_map(fn (stdClass $entry) => [
                'recorded_at' => $entry->recorded_at,
                'kind' => self::ENTRY_PAGES[$entry->kind][1] ?? $entry->kind,
                'entry' => Widget::link((string) $entry->message, $this->entryUrl($entry)),
            ], $this->queries->entries($uuid)), empty: 'No other entries recorded during the request.'),
        ]);
    }

    protected function note(): string
    {
        $limit = (int) RequestTracesModule::config('per_minute', 10);

        return "At most {$limit} request traces are kept each minute, with the values of their queries. Tracing starts once the request is routed: queries run by global middleware are not recorded.";
    }

    protected function entryUrl(stdClass $entry): ?string
    {
        $module = self::ENTRY_PAGES[$entry->kind][0] ?? null;

        // Occurrences have no page of their own: their exception group's lists them.
        return $module === null || ! $this->spyglass->enabled($module) ? null : $module.'/'.($entry->kind === 'exception' ? $entry->signature : $entry->id);
    }

    /**
     * @param  list<mixed>  $statuses
     * @return array<string, string>
     */
    protected static function statusTones(array $statuses): array
    {
        $statuses = array_map(strval(...), array_unique($statuses));

        return array_combine($statuses, array_map(fn (string $status) => match (true) {
            $status >= '500' => 'error',
            $status >= '400' => 'warning',
            default => 'ok',
        }, $statuses));
    }

    protected const array RULE_VALIDATION = [
        'pattern' => ['required', 'string', 'max:255'],
        'user_id' => ['nullable', 'string', 'max:191'],
        'scope' => ['nullable', 'string', 'max:191'],
        'minutes' => ['nullable', 'integer', 'min:1', 'max:1440'],
        'max_traces' => ['nullable', 'integer', 'min:1', 'max:1000'],
    ];

    public function storeRule(Request $request): JsonResponse
    {
        $this->abortWithoutRules();
        $rule = $request->validate(self::RULE_VALIDATION);

        $id = $this->rules->create([
            'pattern' => $rule['pattern'],
            'user_id' => $rule['user_id'] ?? null,
            'scope' => $rule['scope'] ?? null,
            'expires_at' => Spyglass::stamp(Date::now()->addMinutes((int) ($rule['minutes'] ?? 60))),
            'max_traces' => (int) ($rule['max_traces'] ?? 50),
        ]);

        return response()->json(['id' => $id], 201);
    }

    /**
     * Replaces the pattern, user and scope; `minutes` restarts the expiry from now and `max_traces` changes the
     * maximum, both kept when left out.
     */
    public function updateRule(Request $request, string $id): Response
    {
        $this->abortWithoutRules();
        $rule = $request->validate(self::RULE_VALIDATION);

        abort_unless(ctype_digit($id) && $this->rules->update((int) $id, [
            'pattern' => $rule['pattern'],
            'user_id' => $rule['user_id'] ?? null,
            'scope' => $rule['scope'] ?? null,
            ...(isset($rule['minutes']) ? ['expires_at' => Spyglass::stamp(Date::now()->addMinutes((int) $rule['minutes']))] : []),
            ...(isset($rule['max_traces']) ? ['max_traces' => (int) $rule['max_traces']] : []),
        ]), 404);

        return response()->noContent();
    }

    public function deleteRule(string $id): Response
    {
        $this->abortWithoutRules();
        abort_unless(ctype_digit($id) && $this->rules->delete((int) $id), 404);

        return response()->noContent();
    }
}
