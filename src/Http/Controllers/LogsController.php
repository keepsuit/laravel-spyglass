<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Logs\LogQueries;
use Keepsuit\Spyglass\Modules\Logs\LogsModule;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;

/**
 * @internal
 */
class LogsController extends Controller
{
    public function __construct(Spyglass $spyglass, protected LogQueries $queries)
    {
        parent::__construct($spyglass);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        $report = $this->agent($request, 'Logs', function (Reports $reports) use ($request) {
            /** @var value-of<LogsModule::LEVELS> $level */
            $level = $this->filters($request, ['level' => 'in:'.implode(',', LogsModule::LEVELS)])['level'] ?? 'warning';

            return $reports->logs($this->since($request), $level, $this->scope($request), $this->limit($request));
        });

        if ($report !== null) {
            return $report;
        }

        $filters = $this->filters($request, ['range' => 'in:'.implode(',', array_keys(self::HOURS)), 'level' => 'in:'.implode(',', array_keys(LogsModule::TONES)), 'scope' => '']);
        $range = $filters['range'] ?? '24h';
        $from = Buckets::start(self::HOURS[$range], Buckets::HOUR);
        $by = array_filter(['level' => $filters['level'] ?? null, 'scope' => $filters['scope'] ?? null], fn ($value) => $value !== null);
        $entries = $this->queries->entries($by, page: $this->page($request));

        return Widget::page('Logs', [
            LogsModule::chart($this->queries->hourly($from, $by), $from),
            Widget::table('entries', 'Logs', [
                Widget::field('logged_at', 'Logged at', 'datetime'),
                Widget::field('level', 'Level', 'status', LogsModule::TONES),
                Widget::field('message', 'Message'),
                Widget::field('source_type', 'Source type'),
                Widget::field('source', 'Source'),
                Widget::field('scope_label', 'Scope'),
            ], $this->rows($entries->items()), $entries, link: 'logs/{id}', filters: ['level', 'scope']),
        ], [
            $this->rangeFilter($range),
            Widget::filter('level', 'Level', $filters['level'] ?? null, array_map(ucfirst(...), array_combine(array_keys(LogsModule::TONES), array_keys(LogsModule::TONES)))),
            Widget::filter('scope', 'Scope', $filters['scope'] ?? null, suggestions: $this->suggestions($this->queries->scopes(), scopes: true)),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function show(int $id): array
    {
        $entry = $this->queries->entry($id);

        abort_if($entry === null, 404);

        $entry = $this->rows([$entry])[0];

        return Widget::page('Log entry', [
            Widget::details('entry', 'Log entry', [
                Widget::field('logged_at', 'Logged at', 'datetime'),
                Widget::field('level', 'Level', 'status', LogsModule::TONES),
                Widget::field('message', 'Message'),
                Widget::field('source_type', 'Source type'),
                Widget::field('source', 'Source'),
                Widget::field('source_id', 'Source id'),
                Widget::field('scope_label', 'Scope'),
                Widget::field('context', 'Context', 'json'),
                Widget::field('log_context', 'Log context', 'json'),
            ], $entry),
            $this->sources($this->queries->sources((string) $entry['level'], (string) $entry['message'])),
        ]);
    }
}
