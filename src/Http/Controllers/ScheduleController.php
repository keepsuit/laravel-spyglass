<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Spyglass;

/**
 * @internal
 */
class ScheduleController extends Controller
{
    public function __construct(Spyglass $spyglass, protected ScheduleQueries $queries)
    {
        parent::__construct($spyglass);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        if (($report = $this->agent($request, 'Scheduled tasks', fn (Reports $reports) => $reports->schedule($request->boolean('failed'), $this->limit($request)))) !== null) {
            return $report;
        }

        return Widget::page('Schedule', [
            Widget::table('tasks', 'Tasks', [
                Widget::field('name', 'Task', 'label', sortable: true),
                Widget::field('type', 'Type', 'tag'),
                Widget::field('expressions', 'Expression', 'lines'),
                Widget::field('last_status', 'Last run', 'status', ScheduleModule::TONES),
                Widget::field('recent', 'Recent runs', 'runs', ScheduleModule::TONES),
                Widget::field('last_started_at', 'Last started at', 'datetime', sortable: true),
                Widget::field('last_duration_ms', 'Duration', 'duration', sortable: true),
                Widget::field('next_run', 'Next run', 'datetime', sortable: true),
                Widget::field('missed', 'Missed', 'boolean'),
                Widget::field('removed', 'Removed', 'boolean'),
            ], $this->queries->tasks()->map(ScheduleModule::flatten(...)), link: 'schedule/{key}'),
        ]);
    }

    /**
     * @return array<string, mixed>|Response
     */
    public function show(Request $request, string $task): array|Response
    {
        if (($report = $this->agent($request, 'Scheduled task', fn (Reports $reports) => $reports->scheduledTask($task))) !== null) {
            return $report;
        }

        $page = $this->page($request);
        $details = $this->queries->tasks()->firstWhere('key', $task);

        abort_if($details === null, 404);

        $runs = $this->queries->runs($task, page: $page);

        return Widget::page($details['label'].($details['detail'] === null ? '' : " ({$details['detail']})"), [
            Widget::details('task', 'Task', [
                Widget::field('label', 'Task'),
                Widget::field('type', 'Type', 'tag'),
                Widget::field('detail', 'Arguments'),
                Widget::field('command', 'Command', 'code'),
                Widget::field('description', 'Description'),
                Widget::field('schedule_lines', 'Schedule', 'lines'),
                Widget::field('environment_list', 'Environments'),
                Widget::field('without_overlapping', 'Without overlapping', 'boolean'),
                Widget::field('next_run', 'Next run', 'datetime'),
                Widget::field('missed', 'Missed', 'boolean'),
                Widget::field('overlapping', 'Overlapping', 'boolean'),
                Widget::field('removed', 'Removed', 'boolean'),
                Widget::field('last_skipped_at', 'Last skipped at', 'datetime'),
                Widget::field('last_skip_reason', 'Last skip reason'),
                Widget::field('first_seen_at', 'First seen at', 'datetime'),
                Widget::field('last_seen_at', 'Last seen at', 'datetime'),
            ], ScheduleModule::flatten($details), prompt: in_array($details['last_run']['status'] ?? null, ['failed', 'interrupted'], true) ? 'schedule/'.rawurlencode($task).'?format=agent-markdown' : null),
            Widget::table('runs', 'Runs', [
                Widget::field('started_at', 'Started at', 'datetime'),
                Widget::field('status', 'Status', 'status', ScheduleModule::TONES),
                Widget::field('duration_ms', 'Duration', 'duration'),
                Widget::field('exit_code', 'Exit code', 'number'),
                Widget::field('overlapped', 'Overlapped', 'boolean'),
                Widget::field('exception', 'Exception', 'link'),
                Widget::field('host', 'Host'),
                Widget::field('scope_label', 'Scope'),
                Widget::field('output', 'Output'),
            ], array_map(
                fn (array $run) => [...$run, 'exception' => $this->exceptionLink($run['exception_class'], $run['fingerprint'])],
                $this->rows($runs->items()),
            ), $runs),
        ]);
    }
}
