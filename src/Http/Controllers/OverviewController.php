<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Logs\LogQueries;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Text;

/**
 * The home page: what needs attention in each enabled module. Health is left out: its checks can take
 * seconds when a service is down, and the overview refreshes every minute.
 *
 * @internal
 */
class OverviewController extends Controller
{
    protected const int LISTED = 5;

    /**
     * Counted on the first page: the count reads `100+` past it.
     */
    protected const int COUNTED = 100;

    /**
     * @return array<string, mixed>|Response
     */
    public function index(Request $request): array|Response
    {
        if ($format = $this->format($request)) {
            return $this->report($format, 'Spyglass status', app(Reports::class)->status($this->agentOptions($request)['since']));
        }

        $modules = $this->spyglass->modules();
        $metrics = [];
        $groups = [];

        if (isset($modules['exceptions'])) {
            $queries = app(ExceptionQueries::class);
            $unresolved = $queries->groups(['status' => 'unresolved'], perPage: self::COUNTED);
            $count = count($unresolved->items());

            $metrics[] = Widget::metric('unresolved_exceptions', 'Unresolved exceptions', Text::count($count, $unresolved->hasMorePages()), link: 'exceptions?status=unresolved', tone: $count > 0 ? 'error' : 'ok');
            $groups['exceptions'] = Widget::group('exceptions', 'Exceptions', [
                ExceptionsController::chart($queries->hourly($from = Buckets::start(24, self::HOUR)), $from, 'Recorded in 24h'),
                Widget::table('unresolved', 'Unresolved', [
                    Widget::field('class', 'Class'),
                    Widget::field('message', 'Message'),
                    Widget::field('count', 'Count', 'number'),
                    Widget::field('last_seen_at', 'Last seen at', 'datetime'),
                ], array_map(ExceptionsController::group(...), $this->rows(array_slice($unresolved->items(), 0, self::LISTED))),
                    link: 'exceptions/{fingerprint}', empty: 'No unresolved exceptions.'),
            ], more: 'exceptions?status=unresolved', width: 'half');
        }

        if (isset($modules['queue'])) {
            $queries = app(QueueQueries::class);
            $from = Buckets::start(24, 300);
            $totals = $queries->totals($from, now(), [])->first() ?? [];
            $failed = $queries->failedJobs(perPage: self::LISTED);

            $metrics[] = Widget::metric('failed_jobs_total', 'Failed jobs', $failed->total(), link: 'queue', tone: $failed->total() > 0 ? 'error' : 'ok');
            $metrics[] = Widget::metric('processed_jobs', 'Jobs processed in 24h', $totals['processed'] ?? 0, link: 'queue');
            $groups['queue'] = Widget::group('queue', 'Queue', [
                QueueController::chart($queries->series($from, now()), $from, 300, ['processed', 'failed'], label: 'Throughput in 24h'),
                Widget::table('failed_jobs', 'Latest failed jobs', [
                    Widget::field('job', 'Job', 'link'),
                    Widget::field('queue', 'Queue'),
                    Widget::field('exception_class', 'Exception'),
                    Widget::field('failed_at', 'Failed at', 'datetime'),
                ], array_map(fn (array $row) => [...$row, 'job' => $this->jobLink($row['job'])], $this->rows($failed->items())), link: 'queue/failed-jobs/{uuid}', empty: 'No failed jobs.'),
            ], more: 'queue');
        }

        if (isset($modules['schedule'])) {
            $tasks = app(ScheduleQueries::class)->tasks()
                ->reject(fn (array $task) => $task['stale'])
                ->map(fn (array $task) => [...ScheduleController::flatten($task), 'attention' => ScheduleQueries::failing($task)]);
            $attention = $tasks->where('attention', true)->count();

            $metrics[] = Widget::metric('tasks_attention', 'Tasks needing attention', $attention, link: 'schedule', tone: $attention === 0 ? 'ok' : 'warning');
            // Those needing attention first, then the latest run.
            $groups['schedule'] = Widget::group('schedule', 'Schedule', [
                Widget::table('tasks', 'Tasks', [
                    Widget::field('name', 'Task', 'label'),
                    Widget::field('last_status', 'Last run', 'status', ScheduleController::TONES),
                    Widget::field('recent', 'Recent runs', 'runs', ScheduleController::TONES),
                    Widget::field('last_started_at', 'Last started at', 'datetime'),
                    Widget::field('last_duration_ms', 'Duration', 'duration'),
                    Widget::field('next_run', 'Next run', 'datetime'),
                    Widget::field('missed', 'Missed', 'boolean'),
                ], $tasks->sort(fn (array $a, array $b) => [$b['attention'], $b['last_started_at'] ?? ''] <=> [$a['attention'], $a['last_started_at'] ?? ''])->take(self::LISTED)->values(), link: 'schedule/{key}', empty: 'No scheduled tasks yet.'),
            ], more: 'schedule');
        }

        if (isset($modules['logs'])) {
            $queries = app(LogQueries::class);
            $entries = $queries->entries(['from' => now()->subDay()], perPage: self::COUNTED);

            $metrics[] = Widget::metric('log_entries', 'Log entries in 24h', Text::count(count($entries->items()), $entries->hasMorePages()), link: 'logs');
            $groups['logs'] = Widget::group('logs', 'Logs', [
                LogsController::chart($queries->hourly($from = Buckets::start(24, self::HOUR)), $from, 'Recorded in 24h'),
                Widget::table('latest_logs', 'Latest entries', [
                    Widget::field('level', 'Level', 'status', LogsController::TONES),
                    Widget::field('message', 'Message'),
                    Widget::field('logged_at', 'Logged at', 'datetime'),
                ], $this->rows(array_slice($entries->items(), 0, self::LISTED)), link: 'logs/{id}', empty: 'No log entries in the last 24 hours.'),
            ], more: 'logs', width: 'half');
        }

        // Queue and schedule take a full row each, exceptions and logs share the one between.
        $order = array_flip(['queue', 'exceptions', 'logs', 'schedule']);
        uksort($groups, fn (string $a, string $b) => $order[$a] <=> $order[$b]);

        return Widget::page('Overview', [...$metrics, ...array_values($groups)]);
    }
}
