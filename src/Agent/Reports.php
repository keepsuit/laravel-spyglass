<?php

namespace Keepsuit\Spyglass\Agent;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Logs\LogQueries;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\ExceptionFingerprint;
use Keepsuit\Spyglass\Support\Text;
use Throwable;

/**
 * Spyglass data as plain arrays. Only what the dashboard shows: of a job payload, only its retry and timeout settings.
 * Datetimes are UTC.
 *
 * @internal
 */
class Reports
{
    /** PSR-3 levels, least severe first. */
    public const array LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    public const int LIMIT = 20;

    public const int MAX_LIMIT = 100;

    public const int MAX_TEXT = 1000;

    public const int OCCURRENCES = 5;

    /** Frames of a trace always shown from the throw site. */
    protected const int THROW_SITE_FRAMES = 5;

    /** Items listed per module by `status()`. */
    protected const int LISTED = 5;

    /** Runs searched for the last failed one of a task. */
    protected const int RUNS = 100;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * A duration (`30m`, `24h`, `7d`) or a date, in UTC when it has no timezone. `$name` names the option in errors.
     */
    public static function since(string $since, string $name = 'since'): CarbonInterface
    {
        if (preg_match('/^(\d+)([mhd])$/', $since, $match)) {
            return Date::now()->sub(['m' => 'minutes', 'h' => 'hours', 'd' => 'days'][$match[2]], (int) $match[1]);
        }

        try {
            return Date::parse($since, 'UTC');
        } catch (Throwable) {
            throw new InvalidArgumentException("Invalid {$name} [{$since}]: use a duration such as 30m, 24h, 7d, or a date.");
        }
    }

    public static function limit(mixed $limit, string $name = 'limit'): int
    {
        if (! is_numeric($limit) || (int) $limit != $limit || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException("Invalid {$name}: use a number from 1 to ".self::MAX_LIMIT.'.');
        }

        return (int) $limit;
    }

    /**
     * What needs attention in each enabled module: lists since `$since`, current state for tasks and checks.
     *
     * @return array<string, mixed>
     */
    public function status(CarbonInterface $since): array
    {
        $report = ['since' => $this->datetime($since), 'modules' => []];

        if ($this->spyglass->enabled('exceptions')) {
            $report['modules']['exceptions'] = $this->summary('unresolved exceptions', $this->exceptions($since, unresolved: true, limit: self::MAX_LIMIT), 'spyglass:exceptions --unresolved');
        }

        if ($this->spyglass->enabled('queue')) {
            $report['modules']['queue'] = $this->summary('failed jobs', $this->failedJobs($since, limit: self::LISTED), 'spyglass:jobs --failed');
        }

        if ($this->spyglass->enabled('schedule')) {
            $report['modules']['schedule'] = $this->summary('failing tasks', $this->schedule(failed: true, limit: self::LISTED), 'spyglass:schedule --failed');
        }

        if ($this->spyglass->enabled('logs')) {
            $report['modules']['logs'] = $this->summary('warning+ log entries', $this->logs($since, limit: self::MAX_LIMIT), 'spyglass:logs');
        }

        if ($this->spyglass->enabled('health')) {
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
    public function exceptions(CarbonInterface $since, ?string $scope = null, bool $unresolved = false, int $limit = self::LIMIT): array
    {
        $groups = app(ExceptionQueries::class)->groups(array_filter([
            'from' => $since,
            'scope' => $scope,
            'status' => $unresolved ? 'unresolved' : null,
        ], fn ($value) => $value !== null), perPage: $limit);
        $minutes = app(ExceptionQueries::class)->activeMinutes(array_values(array_map(fn (object $group) => (string) data_get($group, 'fingerprint'), $groups->items())), $scope);

        return [
            'since' => $this->datetime($since),
            'scope' => $scope,
            'items' => array_map(fn (object $group) => $this->group($group, $minutes[data_get($group, 'fingerprint')]), $groups->items()),
            'has_more' => $groups->hasMorePages(),
        ];
    }

    /**
     * A group with its sources, its latest occurrences and the trace of the latest one, as `trace()` with `$full`.
     * With a scope, as the dashboard page: totals and occurrences of that scope, sources across scopes. An
     * occurrence message is null when it repeats the group's.
     * `occurrences_sampling` says they are throttled. Null when unknown.
     *
     * @return array<string, mixed>|null
     */
    public function exception(string $fingerprint, ?string $scope = null, int $limit = self::OCCURRENCES, bool $full = false): ?array
    {
        $queries = app(ExceptionQueries::class);
        $group = $queries->group($fingerprint, $scope);

        if ($group === null) {
            return null;
        }

        $occurrences = $this->spyglass->withScopeLabels($queries->occurrences($fingerprint, perPage: $limit, scope: $scope)->items());

        $summary = $this->group($group, $queries->activeMinutes([$fingerprint], $scope)[$fingerprint]);

        return [
            ...$summary,
            'scope' => $scope,
            'trace' => $occurrences === [] ? [] : $this->trace((string) $occurrences[0]['trace'], $full),
            'sources' => array_map(fn (object $source) => [
                'source_type' => $source->source_type,
                'source' => $source->source,
                'count' => (int) $source->count,
                'last_seen_at' => $this->datetime($source->last_seen_at),
            ], $queries->sources($fingerprint, self::LISTED)),
            'occurrences_sampling' => 'at most one a minute per scope; count is '.($scope === null ? 'exact' : 'a lower bound'),
            'occurrences' => array_map(fn (array $occurrence) => [
                'occurred_at' => $this->datetime($occurrence['occurred_at']),
                'message' => ($message = $this->text($occurrence['message'])) === $summary['message'] ? null : $message,
                'cause_class' => $occurrence['cause_class'],
                'cause_message' => $this->text($occurrence['cause_message']),
                'source_type' => $occurrence['source_type'],
                'source' => $occurrence['source'],
                'user_id' => $occurrence['user_id'],
                'scope' => $occurrence['scope'],
                'scope_label' => $occurrence['scope_label'],
                'context' => $this->decode($occurrence['context']),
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
            'since' => $this->datetime($since),
            'scope' => $scope,
            'total' => $jobs->total(),
            'items' => array_map($this->job(...), $this->spyglass->withScopeLabels($jobs->items())),
            'has_more' => $jobs->hasMorePages(),
            'actions' => $this->jobActions(),
        ];
    }

    /**
     * A failed job from the index, with its context, the retry and timeout settings of its payload and its
     * exception group. Null when not in the index or gone from the failer.
     *
     * @return array<string, mixed>|null
     */
    public function failedJob(string $uuid): ?array
    {
        $job = $this->spyglass->withScopeLabels(app(QueueQueries::class)->failedJobs(['uuid' => $uuid], perPage: 1)->items())[0] ?? null;

        $record = $job === null ? null : app(QueueQueries::class)->failedJob($uuid);

        if ($job === null || $record === null) {
            return null;
        }

        $payload = (array) json_decode((string) ($record['payload'] ?? ''), true);

        return [
            ...$this->job($job),
            'context' => $this->decode($job['context']),
            // The rest of the payload is the serialized job: its arguments may hold personal data or secrets.
            'settings' => [
                'maxTries' => $payload['maxTries'] ?? null,
                'maxExceptions' => $payload['maxExceptions'] ?? null,
                'timeout' => $payload['timeout'] ?? null,
                'backoff' => $payload['backoff'] ?? null,
                'retryUntil' => is_int($payload['retryUntil'] ?? null) ? $this->datetime(Date::createFromTimestamp($payload['retryUntil'])) : null,
            ],
            ...$this->exceptionOf($job['fingerprint']),
            'actions' => $this->jobActions($uuid, $job['fingerprint']),
        ];
    }

    /**
     * Scheduled tasks still in the schedule, by label. Failing as `ScheduleQueries::failing()`: current state,
     * so a weekly task can still be failing.
     *
     * @return array<string, mixed>
     */
    public function schedule(bool $failed = false, int $limit = self::LIMIT): array
    {
        $tasks = app(ScheduleQueries::class)->tasks()
            ->reject(fn (array $task) => $task['removed'])
            ->filter(fn (array $task) => ! $failed || ScheduleQueries::failing($task))
            ->values();

        return [
            'items' => $tasks->take($limit)->map($this->task(...))->all(),
            'total' => $tasks->count(),
            'has_more' => $tasks->count() > $limit,
        ];
    }

    /**
     * A scheduled task with its last failed or interrupted run among the latest ones, with the end of its
     * output and its exception group. Null when unknown.
     *
     * @return array<string, mixed>|null
     */
    public function scheduledTask(string $key): ?array
    {
        $queries = app(ScheduleQueries::class);
        $task = $queries->tasks()->firstWhere('key', $key);

        if ($task === null) {
            return null;
        }

        $runs = $this->spyglass->withScopeLabels($queries->runs($key, perPage: self::RUNS)->items());
        $run = collect($runs)->first(fn (array $run) => in_array($run['status'], ['failed', 'interrupted'], true));

        return [
            ...$this->task($task),
            'description' => $task['description'],
            'last_failed_run' => $run === null ? null : [
                'status' => $run['status'],
                'started_at' => $this->datetime($run['started_at']),
                'duration_ms' => $this->int($run['duration_ms']),
                'exit_code' => $this->int($run['exit_code']),
                'host' => $run['host'],
                'scope' => $run['scope'],
                'scope_label' => $run['scope_label'],
                'output_tail' => $this->tail($run['output']),
                ...($this->spyglass->enabled('exceptions') ? ['fingerprint' => $run['fingerprint']] : []),
                ...$this->exceptionOf($run['fingerprint'], $run['exception_class']),
            ],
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
            'since' => $this->datetime($since),
            'level' => $level,
            'scope' => $scope,
            'items' => array_map(fn (array $entry) => [
                'id' => (int) $entry['id'],
                'logged_at' => $this->datetime($entry['logged_at']),
                'level' => $entry['level'],
                'message' => $this->text($entry['message']),
                'source_type' => $entry['source_type'],
                'source' => $entry['source'],
                'scope' => $entry['scope'],
                'scope_label' => $entry['scope_label'],
                'log_context' => $this->text($entry['log_context']),
            ], $this->spyglass->withScopeLabels($entries->items())),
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
            'summary' => Text::count($count, $more)." {$label}",
            'count' => $count,
            'has_more' => $more,
            'items' => array_slice($list['items'], 0, self::LISTED),
            'next' => $command,
        ];
    }

    /**
     * @param  int|null  $activeMinutes  as `ExceptionQueries::activeMinutes()`, null when not read
     * @return array<string, mixed>
     */
    protected function group(object $group, ?int $activeMinutes): array
    {
        $file = data_get($group, 'file');

        return [
            'fingerprint' => data_get($group, 'fingerprint'),
            'class' => data_get($group, 'class'),
            'message' => $this->text(data_get($group, 'message')),
            'location' => $file === null ? null : $file.':'.data_get($group, 'line'),
            'count' => (int) data_get($group, 'count'),
            'status' => data_get($group, 'resolved_at') === null ? 'unresolved' : 'resolved',
            'ongoing' => (bool) data_get($group, 'ongoing'),
            'interval' => data_get($group, 'interval'),
            'active_minutes' => $activeMinutes,
            'first_seen_at' => $this->datetime(data_get($group, 'first_seen_at')),
            'last_seen_at' => $this->datetime(data_get($group, 'last_seen_at')),
            'resolved_at' => $this->datetime(data_get($group, 'resolved_at')),
        ];
    }

    /**
     * @param  array<string, mixed>  $job  an index row with its scope label
     * @return array<string, mixed>
     */
    protected function job(array $job): array
    {
        return [
            'uuid' => $job['uuid'],
            'failed_at' => $this->datetime($job['failed_at']),
            'job' => $job['job'],
            'connection' => $job['connection'],
            'queue' => $job['queue'],
            'attempts' => (int) $job['attempts'],
            'exception_class' => $job['exception_class'],
            ...($this->spyglass->enabled('exceptions') ? ['fingerprint' => $job['fingerprint']] : []),
            'scope' => $job['scope'],
            'scope_label' => $job['scope_label'],
        ];
    }

    /**
     * @return list<string>
     */
    protected function jobActions(string $uuid = '<uuid>', ?string $fingerprint = '<fingerprint>'): array
    {
        return [
            "php artisan spyglass:retry {$uuid}",
            "php artisan spyglass:forget {$uuid}",
            ...($this->spyglass->enabled('exceptions') && $fingerprint !== null ? ["php artisan spyglass:exception {$fingerprint}"] : []),
        ];
    }

    /**
     * The exception group of a failed job or run, as `exception` with the trace of its latest occurrence, while
     * the exceptions module is enabled.
     *
     * @return array<string, mixed>
     */
    protected function exceptionOf(?string $fingerprint, ?string $class = null): array
    {
        if (! $this->spyglass->enabled('exceptions')) {
            return $class === null ? [] : ['exception_class' => $class];
        }

        $queries = app(ExceptionQueries::class);
        $group = $fingerprint === null ? null : $queries->group($fingerprint);
        $latest = $group === null ? null : ($queries->occurrences($fingerprint, perPage: 1)->items()[0] ?? null);

        return [
            ...($class === null ? [] : ['exception_class' => $class]),
            'exception' => $group === null ? null : [
                ...array_intersect_key($this->group($group, null), array_flip(['message', 'location', 'status'])),
                'trace' => $latest === null ? [] : $this->trace((string) data_get($latest, 'trace')),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $task  as `ScheduleQueries::tasks()`
     * @return array<string, mixed>
     */
    protected function task(array $task): array
    {
        return [
            'key' => $task['key'],
            'label' => $task['label'],
            'detail' => $task['detail'],
            'type' => $task['type'],
            'command' => $task['command'],
            'schedules' => array_map(fn (array $schedule) => $schedule['expression'].($schedule['repeat_seconds'] ? " every {$schedule['repeat_seconds']}s" : '')." ({$schedule['timezone']})", $task['schedules']),
            'last_status' => $task['last_run']['status'] ?? null,
            'last_started_at' => $this->datetime($task['last_run']['started_at'] ?? null),
            'last_duration_ms' => $this->int($task['last_run']['duration_ms'] ?? null),
            'missed' => $task['missed'],
            'next_run' => $this->datetime($task['next_run']),
        ];
    }

    /**
     * The first frames from the throw site as they are, vendor included, then application frames with
     * consecutive vendor frames folded into their count. All frames with `$full`.
     *
     * @return list<array<string, mixed>>
     */
    protected function trace(string $json, bool $full = false): array
    {
        $frames = [];

        foreach (array_values((array) json_decode($json, true)) as $index => $frame) {
            $file = is_array($frame) ? ($frame['file'] ?? null) : null;
            $last = array_key_last($frames);

            // Frames outside the base path are stored absolute.
            $application = is_string($file) && ! preg_match('~^(/|[A-Za-z]:[/\\\\])~', $file) && ExceptionFingerprint::isApplication($file);

            if ($full || $index < self::THROW_SITE_FRAMES || $application) {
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

        return mb_strlen($value) <= self::MAX_TEXT ? $value : mb_substr($value, 0, self::MAX_TEXT).'…';
    }

    /**
     * The end of a command output, where errors usually are.
     */
    protected function tail(mixed $value): ?string
    {
        $value = $value === null ? null : (string) $value;

        return $value === null || mb_strlen($value) <= self::MAX_TEXT ? $value : '…'.mb_substr($value, -self::MAX_TEXT);
    }

    /**
     * ISO 8601 in UTC, to the second: drivers return stored datetimes with or without milliseconds.
     */
    protected function datetime(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof DateTimeInterface => Date::instance($value)->utc()->toIso8601ZuluString(),
            default => Date::parse((string) $value, 'UTC')->toIso8601ZuluString(),
        };
    }

    /**
     * Some drivers return integers as strings.
     */
    protected function int(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    protected function decode(mixed $value): mixed
    {
        return is_string($value) ? json_decode($value, true) ?? $value : $value;
    }
}
