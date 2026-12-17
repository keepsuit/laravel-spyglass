<?php

namespace Keepsuit\Spyglass\Agent;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionsModule;
use Keepsuit\Spyglass\Modules\Health\Advisories;
use Keepsuit\Spyglass\Modules\Health\HealthModule;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallQueries;
use Keepsuit\Spyglass\Modules\HttpCalls\HttpCallsModule;
use Keepsuit\Spyglass\Modules\Logs\LogQueries;
use Keepsuit\Spyglass\Modules\Logs\LogsModule;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Modules\Notifications\NotificationQueries;
use Keepsuit\Spyglass\Modules\Notifications\NotificationsModule;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Modules\RequestTraces\RequestTraceQueries;
use Keepsuit\Spyglass\Modules\RequestTraces\RequestTracesModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Status\Summary;
use Keepsuit\Spyglass\Support\ExceptionFingerprint;
use Keepsuit\Spyglass\Support\SafeMessage;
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
    public const int LIMIT = 20;

    public const int MAX_LIMIT = 100;

    public const int MAX_TEXT = 1000;

    public const int OCCURRENCES = 5;

    /** Frames of a trace always shown from the throw site. */
    protected const int THROW_SITE_FRAMES = 5;

    /** Items listed per module by `status()`. */
    public const int LISTED = Summary::LISTED;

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

        [$summaries, $failures] = app(Modules::class)->status($since);
        $report['modules'] = array_map(fn (Summary $summary) => $summary->toArray(), $summaries);

        // Listed, not left out: a missing module would read as nothing needing attention.
        foreach ($failures as $name => $e) {
            $this->spyglass->report("Spyglass could not read the status of the {$name} module", $e);
            $report['modules'][$name] = ['summary' => 'could not be read: '.$e::class.': '.Text::firstLine(SafeMessage::of($e))];
        }

        return $report;
    }

    /**
     * The health checks, run now, and the stored security advisories while they are enabled.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $checks = app(HealthQueries::class)->checks();
        $advisories = Advisories::enabled() ? app(Advisories::class)->forDisplay($checks) : null;

        return [
            'checks' => array_map(fn (array $check) => array_intersect_key($check, array_flip(['key', 'label', 'status', 'value', 'unit', 'message'])), $checks),
            ...(Advisories::enabled() ? ['advisories' => $advisories === null ? Advisories::UNREADABLE : array_map(HealthModule::reportItem(...), $advisories)] : []),
        ];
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
            'items' => array_map(fn (object $group) => ExceptionsModule::reportItem($group, $minutes[data_get($group, 'fingerprint')]), $groups->items()),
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

        $summary = ExceptionsModule::reportItem($group, $queries->activeMinutes([$fingerprint], $scope)[$fingerprint]);

        return [
            ...$summary,
            'scope' => $scope,
            'trace' => $occurrences === [] ? [] : $this->trace((string) $occurrences[0]['trace'], $full),
            'sources' => $this->sources($queries->sources($fingerprint, self::LISTED)),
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
            'items' => array_map(QueueModule::reportItem(...), $this->spyglass->withScopeLabels($jobs->items())),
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
            ...QueueModule::reportItem($job),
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
            'items' => $tasks->take($limit)->map(ScheduleModule::reportItem(...))->all(),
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
            ...ScheduleModule::reportItem($task),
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
     * @param  value-of<LogsModule::LEVELS>  $level
     * @return array<string, mixed>
     */
    public function logs(CarbonInterface $since, string $level = 'warning', ?string $scope = null, int $limit = self::LIMIT): array
    {
        $levels = array_slice(LogsModule::LEVELS, (int) array_search($level, LogsModule::LEVELS, true));

        $entries = app(LogQueries::class)->entries(array_filter(['from' => $since, 'levels' => $levels, 'scope' => $scope], fn ($value) => $value !== null), perPage: $limit);

        return [
            'since' => $this->datetime($since),
            'level' => $level,
            'scope' => $scope,
            'items' => array_map(LogsModule::reportItem(...), $this->spyglass->withScopeLabels($entries->items())),
            'has_more' => $entries->hasMorePages(),
        ];
    }

    /**
     * Failed HTTP calls since `$since`, newest first.
     *
     * @return array<string, mixed>
     */
    public function httpCalls(CarbonInterface $since, ?string $status = null, ?string $host = null, ?string $scope = null, int $limit = self::LIMIT): array
    {
        $calls = app(HttpCallQueries::class)->calls(array_filter(['from' => $since, 'status' => $status, 'host' => $host, 'scope' => $scope], fn ($value) => $value !== null), perPage: $limit);

        return [
            'since' => $this->datetime($since),
            'status' => $status,
            'host' => $host,
            'scope' => $scope,
            'items' => array_map(HttpCallsModule::reportItem(...), $this->spyglass->withScopeLabels($calls->items())),
            'has_more' => $calls->hasMorePages(),
        ];
    }

    /**
     * A failed HTTP call with its context, the sources of its call group and the group's latest failed calls.
     *
     * @return array<string, mixed>|null
     */
    public function httpCall(int $id, int $limit = self::OCCURRENCES): ?array
    {
        $queries = app(HttpCallQueries::class);
        $call = $queries->call($id);

        if ($call === null) {
            return null;
        }

        $call = HttpCallsModule::row($this->spyglass->withScopeLabels([$call])[0]);

        return [
            ...HttpCallsModule::reportItem($call),
            'source_id' => $call['source_id'],
            'context' => $this->decode($call['context']),
            'sources' => $this->sources($queries->sources((string) $call['fingerprint'], self::LISTED)),
            'calls_sampling' => 'at most one a minute per call group, scope and source; source counts are exact',
            'calls' => array_map(HttpCallsModule::reportItem(...), $this->spyglass->withScopeLabels($queries->calls(['fingerprint' => (string) $call['fingerprint']], perPage: $limit)->items())),
        ];
    }

    /**
     * Mail and notification sends since `$since`, newest first, without their recipients.
     *
     * @return array<string, mixed>
     */
    public function notifications(CarbonInterface $since, ?string $outcome = null, ?string $class = null, ?string $channel = null, ?string $scope = null, int $limit = self::LIMIT): array
    {
        $sends = app(NotificationQueries::class)->sends(array_filter(['from' => $since, 'outcome' => $outcome, 'class' => $class, 'channel' => $channel, 'scope' => $scope], fn ($value) => $value !== null), perPage: $limit);

        return [
            'since' => $this->datetime($since),
            'outcome' => $outcome,
            'class' => $class,
            'channel' => $channel,
            'scope' => $scope,
            'items' => array_map(NotificationsModule::reportItem(...), $this->spyglass->withScopeLabels($sends->items())),
            'has_more' => $sends->hasMorePages(),
            'sampling' => 'at most 100 sends stored per request, job, scheduled task or minute',
        ];
    }

    /**
     * A mail or notification send with its context, without its recipients.
     *
     * @return array<string, mixed>|null
     */
    public function notification(int $id): ?array
    {
        $send = app(NotificationQueries::class)->send($id);

        if ($send === null) {
            return null;
        }

        $send = NotificationsModule::row($this->spyglass->withScopeLabels([$send])[0]);

        return [
            ...NotificationsModule::reportItem($send),
            'source_id' => $send['source_id'],
            'context' => $this->decode($send['context']),
            'omitted' => 'mail addresses: open the send on the dashboard',
        ];
    }

    /**
     * Request traces since `$since`, newest first.
     *
     * @return array<string, mixed>
     */
    public function requestTraces(CarbonInterface $since, ?string $scope = null, int $limit = self::LIMIT): array
    {
        $traces = app(RequestTraceQueries::class)->traces($since, $scope, perPage: $limit);

        return [
            'since' => $this->datetime($since),
            'scope' => $scope,
            'items' => array_map(RequestTracesModule::reportItem(...), $this->spyglass->withScopeLabels(array_map(RequestTraceQueries::row(...), $traces->items()))),
            'has_more' => $traces->hasMorePages(),
            ...(RequestTracesModule::rules() ? ['rules' => array_map(fn (array $rule) => [
                'id' => (int) $rule['id'],
                'pattern' => $rule['pattern'],
                'user_id' => $rule['user_id'],
                'scope' => $rule['scope'],
                'expires_at' => Text::iso($rule['expires_at']),
                'traces_count' => (int) $rule['traces_count'],
                'max_traces' => (int) $rule['max_traces'],
                'status' => $rule['status'],
            ], app(RequestTraceQueries::class)->rules())] : []),
        ];
    }

    /**
     * A request trace with its timeline and the entries recorded during it. Without the query bindings, request
     * headers and body, and mail recipients: they can hold personal data, so they stay on the dashboard.
     *
     * @return array<string, mixed>|null
     */
    public function requestTrace(string $uuid): ?array
    {
        $queries = app(RequestTraceQueries::class);
        $trace = $queries->trace($uuid);

        if ($trace === null) {
            return null;
        }

        $trace = $this->spyglass->withScopeLabels([$trace])[0];

        return [
            ...RequestTracesModule::reportItem($trace),
            'route_name' => $trace['route_name'],
            'context' => $this->decode($trace['context']),
            'omitted' => 'query bindings, request headers and body, mail recipients: open the trace on the dashboard',
            'timeline' => array_map(fn (array $event) => array_filter([
                'at_ms' => $event['at'] ?? null,
                'type' => $event['type'] ?? null,
                'text' => $this->text($event['text'] ?? null),
                'duration_ms' => $event['duration_ms'] ?? null,
                ...array_intersect_key($event, array_flip(['level', 'status', 'fingerprint', 'connection'])),
            ], fn ($value) => $value !== null), array_values(array_filter((array) ($trace['timeline'] ?? []), is_array(...)))),
            'entries' => array_map(fn (object $entry) => [
                'kind' => $entry->kind,
                'id' => $entry->kind === 'exceptions' ? null : (int) $entry->id,
                'fingerprint' => $entry->kind === 'exceptions' ? $entry->fingerprint : null,
                'level' => $entry->level,
                'message' => $this->text($entry->message),
                'recorded_at' => $this->datetime($entry->recorded_at),
            ], $queries->entries($uuid, self::MAX_LIMIT)),
        ];
    }

    /**
     * Where an exception group or a call group came from, most frequent first.
     *
     * @param  array<int, object>  $sources
     * @return list<array<string, mixed>>
     */
    protected function sources(array $sources): array
    {
        return array_values(array_map(fn (object $source) => [
            'source_type' => data_get($source, 'source_type'),
            'source' => data_get($source, 'source'),
            'count' => (int) data_get($source, 'count'),
            'last_seen_at' => $this->datetime(data_get($source, 'last_seen_at')),
        ], $sources));
    }

    /**
     * @return list<string>
     */
    protected function jobActions(string $uuid = '<uuid>', ?string $fingerprint = '<fingerprint>'): array
    {
        return [
            "php artisan spyglass:retry {$uuid}",
            "php artisan spyglass:forget {$uuid}",
            ...($this->spyglass->enabled('exceptions') && $fingerprint !== null ? ["php artisan spyglass:exceptions {$fingerprint}"] : []),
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
                ...array_intersect_key(ExceptionsModule::reportItem($group, null), array_flip(['message', 'location', 'status'])),
                'trace' => $latest === null ? [] : $this->trace((string) data_get($latest, 'trace')),
            ],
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
        return Text::excerpt($value, self::MAX_TEXT);
    }

    /**
     * The end of a command output, where errors usually are.
     */
    protected function tail(mixed $value): ?string
    {
        $value = $value === null ? null : (string) $value;

        return $value === null || mb_strlen($value) <= self::MAX_TEXT ? $value : '…'.mb_substr($value, -self::MAX_TEXT);
    }

    protected function datetime(mixed $value): ?string
    {
        return Text::iso($value);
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
