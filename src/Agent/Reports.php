<?php

namespace Keepsuit\Spyglass\Agent;

use Carbon\CarbonInterface;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Logs\LogQueries;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\ExceptionFingerprint;

/**
 * Spyglass data as plain arrays, for the console commands and the JSON and Markdown renderers. Only what the
 * dashboard shows: never job payloads, failer exception text or anything read from outside the Spyglass tables.
 * Datetimes are UTC strings, as stored.
 *
 * @internal
 */
class Reports
{
    /** PSR-3 levels, least severe first. */
    public const array LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    public const int LIMIT = 20;

    public const int MAX_LIMIT = 100;

    public const int TEXT = 1000;

    public const int OCCURRENCES = 5;

    /** Items listed per module by `status()`. */
    protected const int LISTED = 5;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * What needs attention in each enabled module: lists since `$since`, current state for tasks and checks.
     *
     * @return array<string, mixed>
     */
    public function status(CarbonInterface $since): array
    {
        $modules = $this->spyglass->moduleClasses();
        $report = ['since' => $this->utc($since), 'modules' => []];

        if (isset($modules['exceptions'])) {
            $report['modules']['exceptions'] = $this->summary('open exceptions', $this->exceptions($since, open: true, limit: self::MAX_LIMIT), 'spyglass:exceptions --open');
        }

        if (isset($modules['queue'])) {
            $report['modules']['queue'] = $this->summary('failed jobs', $this->failedJobs($since, limit: self::MAX_LIMIT), 'spyglass:jobs --failed');
        }

        if (isset($modules['schedule'])) {
            $report['modules']['schedule'] = $this->summary('failing tasks', $this->schedule(failed: true, limit: self::LISTED), 'spyglass:schedule --failed');
        }

        if (isset($modules['logs'])) {
            $report['modules']['logs'] = $this->summary('warning+ log entries', $this->logs($since, limit: self::MAX_LIMIT), 'spyglass:logs');
        }

        if (isset($modules['health'])) {
            $checks = array_values(array_filter(app(HealthQueries::class)->checks(), fn (array $check) => in_array($check['status'], ['warning', 'error'], true)));
            $report['modules']['health'] = [
                'summary' => count($checks).' failing checks',
                'count' => count($checks),
                'has_more' => false,
                'items' => array_map(fn (array $check) => array_intersect_key($check, array_flip(['key', 'label', 'status', 'value', 'message'])), $checks),
            ];
        }

        return $report;
    }

    /**
     * Exception groups last seen since `$since`, last seen first. With a scope, counts and dates are those of
     * its throttled occurrences, and the status is the group's across scopes.
     *
     * @return array<string, mixed>
     */
    public function exceptions(CarbonInterface $since, ?string $scope = null, bool $open = false, int $limit = self::LIMIT): array
    {
        $groups = app(ExceptionQueries::class)->groups(array_filter([
            'from' => $since,
            'scope' => $scope,
            'status' => $open ? 'unresolved' : null,
        ], fn ($value) => $value !== null), perPage: $limit);

        return [
            'since' => $this->utc($since),
            'scope' => $scope,
            'items' => array_map(fn (object $group) => $this->group($group), $groups->items()),
            'has_more' => $groups->hasMorePages(),
        ];
    }

    /**
     * A group with its sources, its latest occurrences and the trace of the latest one: application frames,
     * consecutive vendor frames folded into their count. Null when unknown.
     *
     * @return array<string, mixed>|null
     */
    public function exception(string $fingerprint): ?array
    {
        $queries = app(ExceptionQueries::class);
        $group = $queries->group($fingerprint);

        if ($group === null) {
            return null;
        }

        $occurrences = $queries->occurrences($fingerprint, perPage: self::OCCURRENCES)->items();

        return [
            ...$this->group($group),
            'trace' => $occurrences === [] ? [] : $this->trace((string) data_get($occurrences[0], 'trace')),
            'sources' => array_map(fn (object $source) => [
                'source_type' => $source->source_type,
                'source' => $source->source,
                'count' => (int) $source->count,
                'last_seen_at' => $source->last_seen_at,
            ], $queries->sources($fingerprint, self::LISTED)),
            'occurrences' => array_map(fn (object $occurrence) => [
                'occurred_at' => data_get($occurrence, 'occurred_at'),
                'message' => $this->text(data_get($occurrence, 'message')),
                'cause_class' => data_get($occurrence, 'cause_class'),
                'cause_message' => $this->text(data_get($occurrence, 'cause_message')),
                'source_type' => data_get($occurrence, 'source_type'),
                'source' => data_get($occurrence, 'source'),
                'user_id' => data_get($occurrence, 'user_id'),
                'scope' => data_get($occurrence, 'scope'),
                'context' => $this->json(data_get($occurrence, 'context')),
            ], $occurrences),
        ];
    }

    /**
     * Failed jobs since `$since`, newest first, from the index: the payload stays in the failer.
     *
     * @return array<string, mixed>
     */
    public function failedJobs(CarbonInterface $since, ?string $scope = null, int $limit = self::LIMIT): array
    {
        $jobs = app(QueueQueries::class)->failedJobs(array_filter(['from' => $since, 'scope' => $scope], fn ($value) => $value !== null), perPage: $limit);

        return [
            'since' => $this->utc($since),
            'scope' => $scope,
            'total' => $jobs->total(),
            'items' => array_map(fn (object $job) => [
                'uuid' => data_get($job, 'uuid'),
                'failed_at' => data_get($job, 'failed_at'),
                'job' => data_get($job, 'job'),
                'connection' => data_get($job, 'connection'),
                'queue' => data_get($job, 'queue'),
                'attempts' => (int) data_get($job, 'attempts'),
                'exception_class' => data_get($job, 'exception_class'),
                'fingerprint' => data_get($job, 'fingerprint'),
                'scope' => data_get($job, 'scope'),
            ], $jobs->items()),
            'has_more' => $jobs->hasMorePages(),
        ];
    }

    /**
     * Scheduled tasks still in the schedule, by label, with their latest run. Failing: the last run failed or
     * was interrupted, or a due run is missing. Current state: a weekly task can still be failing.
     *
     * @return array<string, mixed>
     */
    public function schedule(bool $failed = false, int $limit = self::LIMIT): array
    {
        $queries = app(ScheduleQueries::class);
        $tasks = $queries->tasks()
            ->reject(fn (array $task) => $task['stale'])
            ->filter(fn (array $task) => ! $failed || $task['missed'] || in_array($task['last_run']['status'] ?? null, ['failed', 'interrupted'], true))
            ->values();

        return [
            'items' => $tasks->take($limit)->map(function (array $task) use ($queries) {
                $run = $queries->runs($task['key'], perPage: 1)->items()[0] ?? null;

                return [
                    'key' => $task['key'],
                    'label' => $task['label'],
                    'detail' => $task['detail'],
                    'type' => $task['type'],
                    'command' => $task['command'],
                    'schedules' => array_map(fn (array $schedule) => $schedule['expression'].($schedule['repeat_seconds'] ? " every {$schedule['repeat_seconds']}s" : '')." ({$schedule['timezone']})", $task['schedules']),
                    'last_status' => $task['last_run']['status'] ?? null,
                    'last_started_at' => $task['last_run']['started_at'] ?? null,
                    'missed' => $task['missed'],
                    'next_run' => $task['next_run'] === null ? null : $this->utc($task['next_run']),
                    // Not the task's last run when it is a successful sub-minute one, which is not stored as a run.
                    'last_stored_run' => $run === null ? null : [
                        'status' => data_get($run, 'status'),
                        'started_at' => data_get($run, 'started_at'),
                        'duration_ms' => data_get($run, 'duration_ms'),
                        'exit_code' => data_get($run, 'exit_code'),
                        'exception_class' => data_get($run, 'exception_class'),
                        'fingerprint' => data_get($run, 'fingerprint'),
                        'output_tail' => $this->tail(data_get($run, 'output')),
                    ],
                ];
            })->all(),
            'total' => $tasks->count(),
            'has_more' => $tasks->count() > $limit,
        ];
    }

    /**
     * Log entries at `$level` or above since `$since`, newest first.
     *
     * @param  value-of<self::LEVELS>  $level
     * @return array<string, mixed>
     */
    public function logs(CarbonInterface $since, string $level = 'warning', ?string $scope = null, int $limit = self::LIMIT): array
    {
        $levels = array_slice(self::LEVELS, (int) array_search($level, self::LEVELS, true));

        $entries = app(LogQueries::class)->entries(array_filter(['from' => $since, 'levels' => $levels, 'scope' => $scope], fn ($value) => $value !== null), perPage: $limit);

        return [
            'since' => $this->utc($since),
            'level' => $level,
            'scope' => $scope,
            'items' => array_map(fn (object $entry) => [
                'id' => (int) data_get($entry, 'id'),
                'logged_at' => data_get($entry, 'logged_at'),
                'level' => data_get($entry, 'level'),
                'message' => $this->text(data_get($entry, 'message')),
                'source_type' => data_get($entry, 'source_type'),
                'source' => data_get($entry, 'source'),
                'scope' => data_get($entry, 'scope'),
                // Cut at 4096 characters when stored, so not always valid JSON.
                'log_context' => $this->text(data_get($entry, 'log_context')),
            ], $entries->items()),
            'has_more' => $entries->hasMorePages(),
        ];
    }

    /**
     * @param  array<string, mixed>  $list
     * @return array<string, mixed>
     */
    protected function summary(string $label, array $list, string $command): array
    {
        $count = $list['total'] ?? count($list['items']);
        $more = ! isset($list['total']) && $list['has_more'];

        return [
            'summary' => $count.($more ? '+' : '')." {$label}",
            'count' => $count,
            'has_more' => $more,
            'items' => array_slice($list['items'], 0, self::LISTED),
            'next' => $command,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function group(object $group): array
    {
        $file = data_get($group, 'file');

        return [
            'fingerprint' => data_get($group, 'fingerprint'),
            'class' => data_get($group, 'class'),
            'message' => $this->text(data_get($group, 'message')),
            'location' => $file === null ? null : $file.':'.data_get($group, 'line'),
            'count' => (int) data_get($group, 'count'),
            'status' => data_get($group, 'resolved_at') === null ? 'open' : 'resolved',
            'first_seen_at' => data_get($group, 'first_seen_at'),
            'last_seen_at' => data_get($group, 'last_seen_at'),
            'resolved_at' => data_get($group, 'resolved_at'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function trace(string $json): array
    {
        $frames = [];

        foreach ((array) json_decode($json, true) as $frame) {
            $file = is_array($frame) ? ($frame['file'] ?? null) : null;
            $last = array_key_last($frames);

            // Frames outside the base path are stored absolute.
            if (is_string($file) && ! preg_match('~^(/|[A-Za-z]:[/\\\\])~', $file) && ExceptionFingerprint::isApplication($file)) {
                $frames[] = ['file' => $file, 'line' => $frame['line'] ?? null, 'function' => $frame['function'] ?? null];
            } elseif ($last !== null && isset($frames[$last]['vendor_frames'])) {
                $frames[$last]['vendor_frames']++;
            } else {
                $frames[] = ['vendor_frames' => 1];
            }
        }

        return $frames;
    }

    protected function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;

        return mb_strlen($value) <= self::TEXT ? $value : mb_substr($value, 0, self::TEXT).'…';
    }

    /**
     * The end of a command output, where errors usually are.
     */
    protected function tail(mixed $value): ?string
    {
        $value = $value === null ? null : (string) $value;

        return $value === null || mb_strlen($value) <= self::TEXT ? $value : '…'.mb_substr($value, -self::TEXT);
    }

    protected function json(mixed $value): mixed
    {
        return is_string($value) ? json_decode($value, true) ?? $value : $value;
    }

    protected function utc(CarbonInterface $time): string
    {
        return $time->copy()->utc()->toDateTimeString();
    }
}
