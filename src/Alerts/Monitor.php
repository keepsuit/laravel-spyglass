<?php

namespace Keepsuit\Spyglass\Alerts;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Query\Builder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Logs\LogQueries;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Modules\Schedule\ScheduleQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Support\Text;
use stdClass;
use Throwable;

/**
 * Evaluates the alert conditions and notifies the `alerts.channels` when a key starts failing, is still failing after
 * `alerts.remind_after` hours, and recovers. Each condition reports its keys as an alert (failing) or `false` (ok); a key
 * it leaves out is unknown and keeps its state.
 *
 * An alert's `episode` changes when the failure is a new one even though the key never read ok in between, such as an
 * exception resolved and reopened between two runs. Its `active_at`, when set, is the last time the failure showed:
 * no reminder without a new one.
 *
 * @phpstan-type Alert array{subject: string, resolved: string, lines: list<string>, path: string, prompt: ?string, episode?: ?string, active_at?: ?string}
 * @phpstan-type Condition array{module: string, evaluate: Closure(list<string>): array<string, Alert|false>, confirm?: bool}
 *
 * @internal
 */
class Monitor
{
    public const string TABLE = 'spyglass_alerts';

    /**
     * Minutes back a new exception, failed job or log entry is looked for, and without a new failed job or log entry
     * before their alert is resolved: they have no resolved status.
     */
    public const int WINDOW = 60;

    /** Alerts a condition starts at most per run: the first run after an outage must not flood the channels. */
    protected const int LIMIT = 100;

    /** Seconds the run lock lasts, and the seconds a run sends for: a send started at the cutoff can still last minutes. */
    protected const int LOCK = 600;

    protected const int SEND_FOR = 240;

    /** Hours after which a key its condition no longer reports is forgotten. */
    protected const int FORGET_AFTER = 24;

    /** Seconds within which the next run confirms a pending key: about two runs. Later, it is pending anew. */
    protected const int CONFIRM_WITHIN = 150;

    protected ?CarbonInterface $deadline = null;

    public function __construct(protected Spyglass $spyglass) {}

    public function run(): void
    {
        $channels = $this->channels();

        if ($channels === []) {
            return;
        }

        $this->deadline = Date::now()->addSeconds(self::SEND_FOR);
        $lock = $this->lock();

        if ($lock === false) {
            return;
        }

        try {
            // Its own failures must not feed the exceptions and logs conditions.
            $this->spyglass->ignore(fn () => $this->evaluate($channels));
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not evaluate the alerts', $e);
        } finally {
            try {
                $lock?->release();
            } catch (Throwable) {
                // It expires on its own.
            }
        }
    }

    /**
     * @return array<string, Condition>
     */
    protected function conditions(): array
    {
        return [
            'exceptions' => ['module' => 'exceptions', 'evaluate' => $this->exceptions(...)],
            'schedule' => ['module' => 'schedule', 'evaluate' => $this->schedule(...)],
            // On redis a delayed job reaching the head reads stuck for a moment: stuck on two runs in a row.
            'queues' => ['module' => 'queue', 'evaluate' => $this->queues(...), 'confirm' => true],
            'health' => ['module' => 'health', 'evaluate' => $this->health(...)],
            'failed_jobs' => ['module' => 'queue', 'evaluate' => $this->failedJobs(...)],
            'logs' => ['module' => 'logs', 'evaluate' => $this->logs(...)],
        ];
    }

    /**
     * The configured channels with a route: `env()` leaves the unset ones null.
     *
     * @return array<string, mixed>
     */
    protected function channels(): array
    {
        return array_filter((array) config('spyglass.alerts.channels', []), fn ($route) => filled($route));
    }

    /**
     * The lock against an overlapping run, which would send the same alerts. Null without one, false when another run
     * holds it.
     */
    protected function lock(): Lock|false|null
    {
        try {
            $store = $this->spyglass->cache()->getStore();
            $lock = $store instanceof LockProvider ? $store->lock('spyglass:monitor', self::LOCK) : null;

            return $lock === null || $lock->get() ? $lock : false;
        } catch (Throwable $e) {
            // A duplicate during a cache outage beats no alert, such as the one for the cache itself.
            $this->spyglass->report('Spyglass could not lock the alerts, evaluated without the lock', $e);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $channels
     */
    protected function evaluate(array $channels): void
    {
        $conditions = array_filter(
            $this->conditions(),
            fn (array $definition, string $condition) => config("spyglass.alerts.conditions.{$condition}") && $this->spyglass->enabled($definition['module']),
            ARRAY_FILTER_USE_BOTH,
        );

        $heartbeats = app(Heartbeats::class);
        $pruned = false;

        try {
            $age = $heartbeats->alertsAge();
            $this->prune(array_keys($conditions), $age === null || $age > self::FORGET_AFTER * 3600);
            $pruned = true;
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not forget the expired alerts', $e);
        }

        foreach ($conditions as $condition => $definition) {
            try {
                $this->update($condition, $definition, $channels);
            } catch (Throwable $e) {
                // A pending key is confirmed only by the next evaluation. If this fails too, `CONFIRM_WITHIN` expires it.
                try {
                    $this->table()->where('condition', $condition)->where('status', 'pending')->delete();
                } catch (Throwable) {
                }

                $this->spyglass->report("Spyglass could not evaluate the {$condition} alerts", $e);
            }
        }

        // Not after a failed prune: an outage still has to restamp the keys.
        if ($pruned) {
            $heartbeats->recordAlerts();
        }
    }

    /**
     * Before the evaluation, so a key back on this run is a new failure: without an evaluation there is no recovery to
     * tell. After an outage longer than the expiry the keys are restamped instead: they owe recoveries, and the expiry
     * restarts from this run. The pending ones are dropped.
     *
     * @param  list<string>  $conditions  enabled
     */
    protected function prune(array $conditions, bool $outage): void
    {
        if ($outage) {
            // A confirmation never spans a gap.
            $this->table()->whereIn('condition', $conditions)->where('status', 'pending')->delete();
            $this->table()->whereIn('condition', $conditions)->update(['evaluated_at' => $this->stamp(Date::now())]);
        }

        $this->table()
            ->where(fn (Builder $query) => $query
                ->whereNotIn('condition', $conditions)
                ->orWhere('evaluated_at', '<', $this->stamp(Date::now()->subHours(self::FORGET_AFTER))))
            ->delete();
    }

    /**
     * @param  Condition  $definition
     * @param  array<string, mixed>  $channels
     */
    protected function update(string $condition, array $definition, array $channels): void
    {
        $rows = $this->rows($condition);
        $results = $definition['evaluate'](array_values(array_map(strval(...), $rows->keys()->all())));
        $confirmFrom = Date::now()->subSeconds(self::CONFIRM_WITHIN);

        foreach ($results as $key => $alert) {
            try {
                $key = (string) $key;
                $row = $rows->pull($key);

                if ($alert === false) {
                    if ($row !== null) {
                        $this->resolve($row, $channels);
                    }

                    continue;
                }

                /** @var Alert|null $stored */
                $stored = $row === null ? null : json_decode($row->alert, true);
                $episode = $alert['episode'] ?? null;
                // Its failure supersedes a recovery still owed.
                $fresh = $row === null
                    || $row->status === 'resolved'
                    || ($row->status === 'pending' && Date::parse($row->evaluated_at, 'UTC')->lt($confirmFrom))
                    // Not to null: that is a resolution undone, with no occurrence since.
                    || ($episode !== null && $episode !== ($stored['episode'] ?? null));

                if ($fresh && ($definition['confirm'] ?? false)) {
                    $this->save($condition, $key, 'pending', $alert, []);

                    continue;
                }

                /** @var array<string, string> $notified */
                $notified = $fresh ? [] : (array) json_decode($row->notified, true);

                foreach ($channels as $channel => $route) {
                    $last = $notified[$channel] ?? null;

                    if (($last === null || $this->remind($last, $alert)) && $this->send($channel, $route, $alert, $last === null ? 'failing' : 'reminder')) {
                        // At the send: an occurrence during a slow run is not news to it.
                        $notified[$channel] = $this->stamp(Date::now());
                    }
                }

                $this->save($condition, $key, 'failing', $alert, $notified);
            } catch (Throwable $e) {
                // The next keys must still be told.
                $this->spyglass->report("Spyglass could not update an alert of the {$condition} condition", $e);
            }
        }

        // Unknown on this run: a pending key is confirmed only by the next evaluation.
        foreach ($rows->where('status', 'pending') as $row) {
            $this->table()->where('id', $row->id)->delete();
        }
    }

    /**
     * The state of each key of the condition, by key.
     *
     * @return Collection<string, stdClass>
     */
    protected function rows(string $condition): Collection
    {
        return $this->table()->where('condition', $condition)->get()->keyBy('key');
    }

    /**
     * @param  Alert  $alert
     */
    protected function remind(string $last, array $alert): bool
    {
        $now = Date::now();
        $hours = config('spyglass.alerts.remind_after');
        $last = Date::parse($last, 'UTC');

        return is_numeric($hours) && $hours > 0
            && $last->copy()->addHours((float) $hours)->lte($now)
            && (($alert['active_at'] ?? null) === null || Date::parse($alert['active_at'], 'UTC')->gt($last));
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
            try {
                $this->table()->where('id', $row->id)->delete();
            } catch (Throwable $e) {
                $this->spyglass->report('Spyglass could not forget a recovered alert', $e);
                // Told already: marked, so the next run does not send the recovery again.
                try {
                    $this->table()->where('id', $row->id)->update(['status' => 'resolved', 'notified' => '{}', 'evaluated_at' => $this->stamp(Date::now())]);
                } catch (Throwable) {
                }
            }
        } else {
            $this->table()->where('id', $row->id)->update(['status' => 'resolved', 'notified' => json_encode($notified), 'evaluated_at' => $this->stamp(Date::now())]);
        }
    }

    /**
     * One channel at a time: a channel that throws must not keep the others from being told. Past the deadline, the
     * next run sends instead: the lock would expire first.
     *
     * @param  Alert  $alert
     * @param  'failing'|'reminder'|'resolved'  $state
     */
    protected function send(string $channel, mixed $route, array $alert, string $state): bool
    {
        if ($this->deadline !== null && Date::now()->gt($this->deadline)) {
            return false;
        }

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
    protected function save(string $condition, string $key, string $status, array $alert, array $notified): void
    {
        $this->table()->upsert([
            'condition' => $condition,
            'key_hash' => sha1($key),
            'key' => $key,
            'status' => $status,
            'alert' => json_encode($alert),
            'notified' => json_encode((object) $notified),
            'evaluated_at' => $this->stamp(Date::now()),
        ], ['condition', 'key_hash'], ['status', 'alert', 'notified', 'evaluated_at']);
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
            $resolvedAt = data_get($group, 'resolved_at');

            $results[$fingerprint] = [
                'subject' => ($resolvedAt === null ? 'New' : 'Reopened')." exception: {$class}",
                'resolved' => "Exception resolved: {$class}",
                'lines' => array_values(array_filter([
                    $this->message(data_get($group, 'message')),
                    $file === null ? null : 'Location: '.$file.':'.data_get($group, 'line'),
                    'Occurrences: '.data_get($group, 'count'),
                    'Last seen: '.$this->datetime(data_get($group, 'last_seen_at')),
                ])),
                'path' => 'exceptions/'.rawurlencode($fingerprint),
                'prompt' => 'exceptions/'.rawurlencode($fingerprint).'?format=agent-markdown',
                // The resolution it reopened: another one means it was resolved and reopened again.
                'episode' => $resolvedAt === null ? null : (string) $resolvedAt,
                'active_at' => (string) data_get($group, 'last_seen_at'),
            ];
        }

        return $results;
    }

    /**
     * Tasks whose last run failed or was interrupted, or with a missed run. A task no longer listed is ok; one whose
     * last run is still running is unknown.
     *
     * @param  list<string>  $tasks  failing so far
     * @return array<string, Alert|false>
     */
    protected function schedule(array $tasks): array
    {
        $results = array_fill_keys($tasks, false);

        foreach (app(ScheduleQueries::class)->tasks() as $task) {
            $status = $task['last_run']['status'] ?? null;

            if (! $task['missed'] && $status === 'running') {
                unset($results[$task['key']]);

                continue;
            }

            if ($task['removed'] || ! ScheduleQueries::failing($task)) {
                $results[$task['key']] = false;

                continue;
            }

            $name = $this->taskName($task);
            $status = $task['missed'] ? 'missed' : (string) $status;

            $results[$task['key']] = [
                'subject' => "Scheduled task {$status}: {$name}",
                'resolved' => "Scheduled task recovered: {$name}",
                'lines' => array_values(array_filter([
                    $task['missed'] ? null : 'Started: '.$this->datetime($task['last_run']['started_at']),
                    isset($task['last_run']['exit_code']) && ! $task['missed'] ? 'Exit code: '.$task['last_run']['exit_code'] : null,
                ])),
                'path' => 'schedule/'.rawurlencode($task['key']),
                'prompt' => $task['missed'] ? null : 'schedule/'.rawurlencode($task['key']).'?format=agent-markdown',
            ];
        }

        return $results;
    }

    /**
     * Its description, else a name without the command line, whose arguments, or environment for a shell command, can
     * hold secrets: an Artisan command's name alone, which stops at the first character a name cannot hold, such as a
     * redirection.
     *
     * @param  array<string, mixed>  $task  as `ScheduleQueries::tasks()`
     */
    protected function taskName(array $task): string
    {
        return match (true) {
            filled($task['description']) => (string) $task['description'],
            $task['type'] === 'command' => preg_match('/^[\w:.-]+/u', trim((string) $task['label']), $name) === 1 ? $name[0] : 'artisan command',
            $task['type'] === 'exec' => 'shell command',
            default => (string) $task['label'],
        };
    }

    /**
     * Stuck queues, by `connection:queue`. A queue whose age is unavailable is unknown, never ok.
     *
     * @return array<string, Alert|false>
     */
    protected function queues(): array
    {
        $results = [];

        foreach (app(QueueQueries::class)->heartbeats() as $queue) {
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
                    'lines' => array_filter([$this->message($check['message'])]),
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
        $results = array_fill_keys($jobs, false);

        foreach (app(QueueQueries::class)->failedJobClasses(Date::now()->subMinutes(self::WINDOW), $jobs, self::LIMIT) as $row) {
            $job = (string) data_get($row, 'job');

            $results[$job] = [
                'subject' => "Failed jobs: {$job}",
                'resolved' => 'No failed jobs for '.self::WINDOW." minutes: {$job}",
                'lines' => [
                    'Failed in the last '.self::WINDOW.' minutes: '.data_get($row, 'count'),
                    'Last failed: '.$this->datetime(data_get($row, 'last_failed_at')),
                ],
                'path' => 'queue?'.http_build_query(['job' => $job]),
                'prompt' => 'queue/failed-jobs/'.rawurlencode((string) data_get($row, 'uuid')).'?format=agent-markdown',
            ];
        }

        return $results;
    }

    /**
     * Log messages at `critical` or above in the window, by fingerprint.
     *
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function logs(array $fingerprints): array
    {
        $results = array_fill_keys($fingerprints, false);

        foreach (app(LogQueries::class)->messages(['critical', 'alert', 'emergency'], Date::now()->subMinutes(self::WINDOW), $fingerprints, self::LIMIT) as $row) {
            $level = ucfirst((string) data_get($row, 'level'));
            $message = $this->message(data_get($row, 'message'), 100);

            $results[(string) data_get($row, 'fingerprint')] = [
                'subject' => "{$level} log: {$message}",
                'resolved' => "{$level} log quiet for ".self::WINDOW." minutes: {$message}",
                // Entries are throttled to one a minute per message, scope and source.
                'lines' => ['Entries in the last '.self::WINDOW.' minutes: at least '.data_get($row, 'count')],
                'path' => 'logs/'.data_get($row, 'id'),
                'prompt' => null,
            ];
        }

        return $results;
    }

    /**
     * The first line, clipped: a message can embed a stack trace.
     */
    protected function message(mixed $value, int $length = 200): ?string
    {
        // Valid UTF-8 first: the pattern fails on anything else.
        $line = trim((preg_split('/\R/u', mb_scrub((string) $value, 'UTF-8'), 2) ?: [''])[0]);

        return $line === '' ? null : (mb_strlen($line, 'UTF-8') > $length ? Text::clip($line, $length).'…' : $line);
    }

    protected function datetime(mixed $value): string
    {
        return Date::parse((string) $value, 'UTC')->format('Y-m-d H:i:s').' UTC';
    }

    protected function stamp(CarbonInterface $time): string
    {
        return $time->copy()->utc()->format('Y-m-d H:i:s.v');
    }
}
