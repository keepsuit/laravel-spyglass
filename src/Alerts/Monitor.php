<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Query\Builder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Logs\LogsModule;
use Keepsuit\Spyglass\Modules\Queue\QueueModule;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Support\Text;
use stdClass;
use Throwable;

/**
 * Evaluates the alert conditions and notifies the `alerts.channels` when one starts failing, is still failing after
 * `alerts.remind_after` hours, and recovers. Each condition reports its keys as an alert (failing) or `false` (ok); a key
 * it leaves out is unknown and keeps its state.
 *
 * @phpstan-type Alert array{subject: string, resolved: string, lines: list<string>, path: string, prompt: ?string}
 *
 * @internal
 */
class Monitor
{
    public const string TABLE = 'spyglass_alerts';

    /** Conditions, with the module each one needs. */
    public const array CONDITIONS = [
        'exceptions' => 'exceptions',
        'schedule' => 'schedule',
        'queues' => 'queue',
        'health' => 'health',
        'failed_jobs' => 'queue',
        'logs' => 'logs',
    ];

    /**
     * Minutes back a new exception, failed job or log entry is looked for, and without a new failed job or log entry
     * before their alert is resolved: they have no resolved status.
     */
    public const int WINDOW = 60;

    /** Alerts a condition starts at most per run: the first run after an outage must not flood the channels. */
    protected const int LIMIT = 100;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * The configured channels with a route: `env()` leaves the unset ones null.
     *
     * @return array<string, mixed>
     */
    protected static function channels(): array
    {
        return array_filter((array) config('spyglass.alerts.channels', []), fn ($route) => filled($route));
    }

    public function run(): void
    {
        $channels = self::channels();

        if ($channels === []) {
            return;
        }

        try {
            // An overlapping run would send its alerts twice. Expires on its own if the process dies.
            $store = $this->spyglass->cache()->getStore();
            $lock = $store instanceof LockProvider ? $store->lock('spyglass:monitor', 300) : null;

            if ($lock !== null && ! $lock->get()) {
                return;
            }

            try {
                // Its own failures must not feed the exceptions and logs conditions.
                $this->spyglass->ignore(fn () => $this->evaluate($channels));
            } finally {
                $lock?->release();
            }
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not evaluate the alerts', $e);
        }
    }

    /**
     * @param  array<string, mixed>  $channels
     */
    protected function evaluate(array $channels): void
    {
        foreach (self::CONDITIONS as $condition => $module) {
            if (! config("spyglass.alerts.conditions.{$condition}") || ! $this->spyglass->enabled($module)) {
                continue;
            }

            try {
                $this->update($condition, $channels);
            } catch (Throwable $e) {
                $this->spyglass->report("Spyglass could not evaluate the {$condition} alerts", $e);
            }
        }
    }

    /**
     * @param  key-of<self::CONDITIONS>  $condition
     * @param  array<string, mixed>  $channels
     */
    protected function update(string $condition, array $channels): void
    {
        $rows = $this->table()->where('condition', $condition)->get()->keyBy('key');
        $keys = array_values(array_map(strval(...), $rows->keys()->all()));
        $remind = config('spyglass.alerts.remind_after');
        $now = Date::now('UTC');

        $results = match ($condition) {
            'exceptions' => $this->exceptions($keys),
            'schedule' => $this->schedule($keys),
            'queues' => $this->queues(),
            'health' => $this->health(),
            'failed_jobs' => $this->failedJobs($keys),
            'logs' => $this->logs($keys),
        };

        foreach ($results as $key => $alert) {
            $key = (string) $key;
            $row = $rows->pull($key);

            if ($alert === false) {
                if ($row !== null) {
                    $this->resolve($row, $channels);
                }

                continue;
            }

            // On redis a delayed job reaching the head reads stuck for a moment: stuck on two runs in a row.
            if ($row === null && $condition === 'queues') {
                $this->save($condition, $key, 'pending', $alert, [], $now->format('Y-m-d H:i:s.v'));

                continue;
            }

            /** @var array<string, string> $notified */
            $notified = $row === null ? [] : (array) json_decode($row->notified, true);

            foreach ($channels as $channel => $route) {
                $last = $notified[$channel] ?? null;
                $due = $last === null || (is_numeric($remind) && $remind > 0 && Date::parse($last, 'UTC')->addHours((float) $remind)->lte($now));

                if ($due && $this->send($channel, $route, $alert, $last === null ? 'failing' : 'reminder')) {
                    $notified[$channel] = $now->format('Y-m-d H:i:s.v');
                }
            }

            $this->save($condition, $key, 'failing', $alert, $notified, $row->failing_since ?? $now->format('Y-m-d H:i:s.v'));
        }

        // Unknown on this run: two runs in a row are no longer certain.
        foreach ($rows->where('status', 'pending') as $row) {
            $this->table()->where('id', $row->id)->delete();
        }
    }

    /**
     * Tell every channel told of the failure, then forget the alert. A failure told nobody resolves silently.
     *
     * @param  array<string, mixed>  $channels
     */
    protected function resolve(stdClass $row, array $channels): void
    {
        /** @var array<string, string> $notified */
        $notified = (array) json_decode($row->notified, true);
        /** @var Alert $alert */
        $alert = json_decode($row->alert, true);

        foreach (array_keys($notified) as $channel) {
            if (! array_key_exists($channel, $channels) || $this->send($channel, $channels[$channel], $alert, 'resolved')) {
                unset($notified[$channel]);
            }
        }

        if ($notified === []) {
            $this->table()->where('id', $row->id)->delete();
        } else {
            $this->table()->where('id', $row->id)->update(['status' => 'resolved', 'notified' => json_encode($notified)]);
        }
    }

    /**
     * One channel at a time: a channel that throws must not keep the others from being told.
     *
     * @param  Alert  $alert
     * @param  'failing'|'reminder'|'resolved'  $state
     */
    protected function send(string $channel, mixed $route, array $alert, string $state): bool
    {
        try {
            (new AnonymousNotifiable)->route($channel, $route)->notifyNow(new AlertNotification($alert, $state));

            return true;
        } catch (Throwable $e) {
            $this->spyglass->report("Spyglass could not send an alert on the [{$channel}] channel", $e);

            return false;
        }
    }

    /**
     * @param  Alert  $alert
     * @param  array<string, string>  $notified
     */
    protected function save(string $condition, string $key, string $status, array $alert, array $notified, string $failingSince): void
    {
        $this->table()->upsert([
            'condition' => $condition,
            'key_hash' => sha1($key),
            'key' => $key,
            'status' => $status,
            'alert' => json_encode($alert),
            'notified' => json_encode((object) $notified),
            'failing_since' => $failingSince,
        ], ['condition', 'key_hash'], ['status', 'alert', 'notified']);
    }

    protected function table(): Builder
    {
        return $this->spyglass->connection()->table(self::TABLE);
    }

    /**
     * New or reopened exception groups, failing until resolved.
     *
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function exceptions(array $fingerprints): array
    {
        $results = array_fill_keys($fingerprints, false);

        foreach (app(ExceptionQueries::class)->unresolved(Date::now()->subMinutes(self::WINDOW), $fingerprints, self::LIMIT) as $group) {
            $fingerprint = (string) data_get($group, 'fingerprint');
            $class = (string) data_get($group, 'class');
            $file = data_get($group, 'file');

            $results[$fingerprint] = [
                'subject' => (data_get($group, 'resolved_at') === null ? 'New' : 'Reopened')." exception: {$class}",
                'resolved' => "Exception resolved: {$class}",
                'lines' => array_values(array_filter([
                    $this->clip(data_get($group, 'message')),
                    $file === null ? null : 'Location: '.$file.':'.data_get($group, 'line'),
                    'Occurrences: '.data_get($group, 'count'),
                    'Last seen: '.$this->datetime(data_get($group, 'last_seen_at')),
                ])),
                'path' => 'exceptions/'.rawurlencode($fingerprint),
                'prompt' => 'exceptions/'.rawurlencode($fingerprint).'?format=agent-markdown',
            ];
        }

        return $results;
    }

    /**
     * Tasks whose last run failed or was interrupted, or with a missed run. A task no longer listed is ok.
     *
     * @param  list<string>  $tasks  failing so far
     * @return array<string, Alert|false>
     */
    protected function schedule(array $tasks): array
    {
        $results = array_fill_keys($tasks, false);

        foreach (app(ScheduleQueries::class)->tasks() as $task) {
            if ($task['removed'] || ! ScheduleQueries::failing($task)) {
                $results[$task['key']] = false;

                continue;
            }

            $status = $task['missed'] ? 'missed' : (string) $task['last_run']['status'];

            $results[$task['key']] = [
                'subject' => "Scheduled task {$status}: {$task['label']}",
                'resolved' => "Scheduled task recovered: {$task['label']}",
                'lines' => array_values(array_filter([
                    $task['command'] === null ? null : 'Command: '.$this->clip($task['command']),
                    $task['missed'] ? null : 'Started: '.$this->datetime($task['last_run']['started_at']),
                    isset($task['last_run']['exit_code']) ? 'Exit code: '.$task['last_run']['exit_code'] : null,
                ])),
                'path' => 'schedule/'.rawurlencode($task['key']),
                'prompt' => $task['missed'] ? null : 'schedule/'.rawurlencode($task['key']).'?format=agent-markdown',
            ];
        }

        return $results;
    }

    /**
     * Stuck queues, by `connection:queue`. A queue whose age is unavailable is unknown, never ok.
     *
     * @return array<string, Alert|false>
     */
    protected function queues(): array
    {
        $results = [];

        foreach (app(Heartbeats::class)->queues() as $queue) {
            if ($queue['stuck'] === null) {
                continue;
            }

            $name = "{$queue['connection']} / {$queue['queue']}";

            $results["{$queue['connection']}:{$queue['queue']}"] = $queue['stuck'] ? [
                'subject' => "Queue stuck: {$name}",
                'resolved' => "Queue no longer stuck: {$name}",
                'lines' => [
                    'Oldest pending job: '.Text::interval((int) $queue['oldest_pending_seconds']).' (threshold '.Text::interval($queue['stuck_after_seconds']).')',
                    'Pending jobs: '.$queue['pending'],
                ],
                'path' => 'queue?'.http_build_query(['queue' => $queue['queue']]),
                'prompt' => null,
            ] : false;
        }

        return $results;
    }

    /**
     * Checks in error. A warning, such as a skipped check, is unknown.
     *
     * @return array<string, Alert|false>
     */
    protected function health(): array
    {
        $results = [];

        foreach (app(HealthQueries::class)->checks() as $check) {
            if ($check['status'] !== 'warning') {
                $results[$check['key']] = $check['status'] === 'error' ? [
                    'subject' => "Health check in error: {$check['label']}",
                    'resolved' => "Health check recovered: {$check['label']}",
                    'lines' => array_filter([$this->clip($check['message'])]),
                    'path' => 'health',
                    'prompt' => null,
                ] : false;
            }
        }

        return $results;
    }

    /**
     * Job classes with a failed job in the window.
     *
     * @param  list<string>  $jobs  failing so far
     * @return array<string, Alert|false>
     */
    protected function failedJobs(array $jobs): array
    {
        $query = fn () => $this->spyglass->connection()->table(QueueModule::FAILED_JOBS)
            ->select('job')
            ->selectRaw('count(*) as count, max(failed_at) as last_failed_at')
            ->where('failed_at', '>=', Spyglass::utc(Date::now()->subMinutes(self::WINDOW)))
            ->groupBy('job');

        return $this->recent($jobs, $query, 'job', fn (stdClass $row) => [
            'subject' => "Failed jobs: {$row->job}",
            'resolved' => 'No failed jobs for '.self::WINDOW." minutes: {$row->job}",
            'lines' => [
                'Failed in the last '.self::WINDOW.' minutes: '.$row->count,
                'Last failed: '.$this->datetime($row->last_failed_at),
            ],
            'path' => 'queue?'.http_build_query(['job' => $row->job]),
            'prompt' => null,
        ]);
    }

    /**
     * Log messages at `critical` or above in the window, by fingerprint.
     *
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function logs(array $fingerprints): array
    {
        $query = fn () => $this->spyglass->connection()->table(LogsModule::ENTRIES)
            ->select('signature', 'level')
            ->selectRaw('count(*) as count, max(id) as id, max(message) as message')
            ->where('kind', 'log')
            ->whereIn('level', ['critical', 'alert', 'emergency'])
            ->where('recorded_at', '>=', Date::now('UTC')->subMinutes(self::WINDOW)->format('Y-m-d H:i:s.v'))
            ->groupBy('signature', 'level');

        return $this->recent($fingerprints, $query, 'signature', function (stdClass $row) {
            $message = $this->clip($row->message, 100);

            return [
                'subject' => ucfirst($row->level)." log: {$message}",
                'resolved' => ucfirst($row->level).' log quiet for '.self::WINDOW." minutes: {$message}",
                'lines' => [
                    // Entries are throttled to one a minute per message, scope and source.
                    'Entries in the last '.self::WINDOW.' minutes: at least '.$row->count,
                ],
                'path' => 'logs/'.$row->id,
                'prompt' => null,
            ];
        });
    }

    /**
     * The groups of `$query`: the most recent ones up to the limit, and those of the keys failing so far, which are ok
     * when not found.
     *
     * @param  list<string>  $keys
     * @param  callable(): Builder  $query
     * @param  callable(stdClass): Alert  $alert
     * @return array<string, Alert|false>
     */
    protected function recent(array $keys, callable $query, string $column, callable $alert): array
    {
        // Past the known keys: a new one must not wait behind them.
        $known = array_flip($keys);
        $rows = $query()->orderByDesc('count')->limit(self::LIMIT + count($keys))->get()
            ->reject(fn (stdClass $row) => isset($known[(string) $row->{$column}]))
            ->take(self::LIMIT)
            ->all();

        foreach (array_chunk($keys, 500) as $chunk) {
            array_push($rows, ...$query()->whereIn($column, $chunk)->get()->all());
        }

        $results = array_fill_keys($keys, false);

        foreach ($rows as $row) {
            $results[(string) $row->{$column}] = $alert($row);
        }

        return $results;
    }

    protected function clip(mixed $value, int $length = 200): ?string
    {
        return $value === null || $value === '' ? null : Text::clip((string) $value, $length).(mb_strlen((string) $value) > $length ? '…' : '');
    }

    protected function datetime(mixed $value): string
    {
        return Date::parse((string) $value, 'UTC')->format('Y-m-d H:i:s').' UTC';
    }
}
