<?php

namespace Keepsuit\Spyglass\Alerts;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Query\Builder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Support\Text;
use stdClass;
use Throwable;

/**
 * Evaluates the alert conditions of the enabled modules and notifies the `alerts.channels` when a key starts failing,
 * is still failing after `alerts.remind_after` hours, and recovers. A condition is stored as `{module}.{name}`.
 *
 * @phpstan-type StoredAlert array{subject: string, resolved: string, lines: list<string>, path: ?string, prompt: ?string, episode: ?string, active_at: ?string}
 *
 * @internal
 */
class Monitor
{
    public const string TABLE = 'spyglass_alerts';

    /** Minutes back a condition looks for new failures, the `$since` of its evaluation. */
    protected const int WINDOW = 60;

    /** Keys a condition starts failing per run: the first run after an outage must not flood the channels. */
    protected const int LIMIT = 100;

    protected const int LINES = 10;

    /** Seconds the run lock lasts, well past `SEND_FOR`: a send started at the cutoff can still last minutes. */
    protected const int LOCK = 600;

    /** Seconds a run sends for: the next run sends the rest. */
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
                // It is released when its time runs out.
            }
        }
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
        $conditions = [];
        $failed = [];

        foreach ($this->spyglass->modules() as $module => $instance) {
            try {
                $conditions += $this->conditions($module, $instance);
            } catch (Throwable $e) {
                $failed[] = "{$module}.";
                $this->spyglass->report("Spyglass could not read the alert conditions of the {$module} module", $e);
            }
        }

        $heartbeats = app(Heartbeats::class);
        $pruned = false;

        try {
            $age = $heartbeats->alertsAge();
            // Its alerts are kept as unknown: the prune would forget them.
            $kept = $failed === [] ? [] : $this->table()->distinct()->pluck('condition')
                ->filter(fn (string $condition) => Str::startsWith($condition, $failed))
                ->values()->all();

            if ($kept !== []) {
                // Unknown on this run: a pending key is confirmed only by the next evaluation.
                $this->table()->whereIn('condition', $kept)->where('status', AlertStatus::Pending)->delete();
            }

            $this->prune([...array_keys($conditions), ...$kept], $age === null || $age > self::FORGET_AFTER * 3600);
            $pruned = true;
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not forget the alerts past their retention', $e);
        }

        foreach ($conditions as $id => $condition) {
            try {
                $this->update($id, $condition, $channels);
            } catch (Throwable $e) {
                // A pending key is confirmed only by the next evaluation. If this fails too, `CONFIRM_WITHIN` drops it.
                try {
                    $this->table()->where('condition', $id)->where('status', AlertStatus::Pending)->delete();
                } catch (Throwable) {
                }

                $this->spyglass->report("Spyglass could not evaluate the {$id} alerts", $e);
            }
        }

        // Not after a failed prune: an outage still has to restamp the keys.
        if ($pruned) {
            $heartbeats->recordAlerts();
        }
    }

    /**
     * The conditions of a module turned on, by `{module}.{name}`.
     *
     * @return array<string, Condition>
     */
    protected function conditions(string $module, Module $instance): array
    {
        $options = $instance::config('alerts');
        $conditions = [];

        if ($options === false) {
            return [];
        }

        foreach ($instance->alerts() as $condition) {
            $id = "{$module}.{$condition->name}";

            if (array_key_exists($id, $conditions)) {
                throw new InvalidArgumentException("Spyglass alert condition [{$id}] is declared twice.");
            }

            if (is_array($options) ? ($options[$condition->name] ?? $condition->enabledByDefault) : $condition->enabledByDefault) {
                $conditions[$id] = $condition;
            }
        }

        return $conditions;
    }

    /**
     * Before the evaluation, so a key back on this run is a new failure. After an outage longer than `FORGET_AFTER`
     * the keys are restamped instead: they owe recoveries, and their retention restarts from this run.
     *
     * @param  list<string>  $conditions  enabled
     */
    protected function prune(array $conditions, bool $outage): void
    {
        if ($outage) {
            // A confirmation never spans a gap.
            $this->table()->whereIn('condition', $conditions)->where('status', AlertStatus::Pending)->delete();
            $this->table()->whereIn('condition', $conditions)->update(['evaluated_at' => Spyglass::stamp(Date::now())]);
        }

        $this->table()
            ->where(fn (Builder $query) => $query
                ->whereNotIn('condition', $conditions)
                ->orWhere('evaluated_at', '<', Spyglass::stamp(Date::now()->subHours(self::FORGET_AFTER))))
            ->delete();
    }

    /**
     * @param  string  $id  `{module}.{name}`
     * @param  array<string, mixed>  $channels
     */
    protected function update(string $id, Condition $condition, array $channels): void
    {
        $rows = $this->rows($id);
        $results = ($condition->evaluate)(array_values(array_map(strval(...), $rows->keys()->all())), Date::now()->subMinutes(self::WINDOW), self::LIMIT);
        $confirmFrom = Date::now()->subSeconds(self::CONFIRM_WITHIN);
        $started = 0;

        foreach ($results as $key => $alert) {
            // Unknown, as a key left out.
            if ($alert === null) {
                continue;
            }

            try {
                $key = (string) $key;
                $row = $rows->get($key);

                if ($alert === false) {
                    $rows->forget($key);

                    if ($row !== null) {
                        $this->resolve($row, $channels);
                    }

                    continue;
                }

                $alert = $this->stored($alert, $id, $key);
                /** @var StoredAlert|null $stored */
                $stored = $row === null ? null : json_decode($row->alert, true);
                $episode = $alert['episode'];
                // Its failure supersedes a recovery still owed.
                $fresh = $row === null
                    || $row->status === AlertStatus::Resolved->value
                    || ($row->status === AlertStatus::Pending->value && Date::parse($row->evaluated_at, 'UTC')->lt($confirmFrom))
                    // Not to null: that is a resolution undone, with no occurrence since.
                    || ($episode !== null && $episode !== ($stored['episode'] ?? null));

                // Past the limit it stays unknown: a later run starts it.
                if ($fresh && ++$started > self::LIMIT) {
                    continue;
                }

                $rows->forget($key);

                if ($fresh && $condition->confirm) {
                    $this->save($id, $key, AlertStatus::Pending, $alert, []);

                    continue;
                }

                /** @var array<string, string> $notified */
                $notified = $fresh ? [] : (array) json_decode($row->notified, true);

                foreach ($channels as $channel => $route) {
                    $last = $notified[$channel] ?? null;

                    if (($last === null || $this->remind($last, $alert)) && $this->send($channel, $route, $alert, $last === null ? NotificationKind::Failing : NotificationKind::Reminder)) {
                        // At the send: an occurrence during a slow run is not news to it.
                        $notified[$channel] = Spyglass::stamp(Date::now());
                    }
                }

                $this->save($id, $key, AlertStatus::Failing, $alert, $notified);
            } catch (Throwable $e) {
                // The next keys must still be told.
                $this->spyglass->report("Spyglass could not update an alert of the {$id} condition", $e);
            }
        }

        // Unknown on this run: a pending key is confirmed only by the next evaluation.
        foreach ($rows->where('status', AlertStatus::Pending->value) as $row) {
            $this->table()->where('id', $row->id)->delete();
        }
    }

    /**
     * @return Collection<string, stdClass>
     */
    protected function rows(string $condition): Collection
    {
        return $this->table()->where('condition', $condition)->get()->keyBy('key');
    }

    /**
     * @param  StoredAlert  $alert
     */
    protected function remind(string $last, array $alert): bool
    {
        $now = Date::now();
        $hours = config('spyglass.alerts.remind_after');
        $last = Date::parse($last, 'UTC');

        return is_numeric($hours) && $hours > 0
            && $last->copy()->addHours((float) $hours)->lte($now)
            && ($alert['active_at'] === null || Date::parse($alert['active_at'], 'UTC')->gt($last));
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
        /** @var StoredAlert $alert */
        $alert = json_decode($row->alert, true);

        foreach (array_keys($notified) as $channel) {
            if (! array_key_exists($channel, $channels) || $this->send($channel, $channels[$channel], $alert, NotificationKind::Resolved)) {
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
                    $this->table()->where('id', $row->id)->update(['status' => AlertStatus::Resolved, 'notified' => '{}', 'evaluated_at' => Spyglass::stamp(Date::now())]);
                } catch (Throwable) {
                }
            }
        } else {
            $this->table()->where('id', $row->id)->update(['status' => AlertStatus::Resolved, 'notified' => json_encode($notified), 'evaluated_at' => Spyglass::stamp(Date::now())]);
        }
    }

    /**
     * One channel at a time: a channel that throws must not keep the others from being told. Past the deadline, the
     * next run sends instead: the lock would run out first.
     *
     * @param  StoredAlert  $alert
     */
    protected function send(string $channel, mixed $route, array $alert, NotificationKind $kind): bool
    {
        if ($this->deadline !== null && Date::now()->gt($this->deadline)) {
            return false;
        }

        try {
            (new AnonymousNotifiable)->route($channel, $route)->notifyNow(new AlertNotification($alert, $kind));

            return true;
        } catch (Throwable $e) {
            $this->spyglass->report("Spyglass could not send an alert on the [{$channel}] channel", $e);

            return false;
        }
    }

    /**
     * @param  StoredAlert  $alert
     * @param  array<string, string>  $notified
     */
    protected function save(string $condition, string $key, AlertStatus $status, array $alert, array $notified): void
    {
        $this->table()->upsert([
            'condition' => $condition,
            'key_hash' => sha1($key),
            'key' => $key,
            'status' => $status,
            'alert' => json_encode($alert),
            'notified' => json_encode((object) $notified),
            'evaluated_at' => Spyglass::stamp(Date::now()),
        ], ['condition', 'key_hash'], ['status', 'alert', 'notified', 'evaluated_at']);
    }

    /**
     * As stored and sent, whatever the module did: only the first line of each text, so no trace reaches a channel, and
     * only a path and a prompt that fit in a URL.
     *
     * @return StoredAlert
     */
    protected function stored(Alert $alert, string $id, string $key): array
    {
        $fallback = (string) Text::firstLine("{$id}: {$key}");
        $url = fn (?string $path) => $path !== null && preg_match('/^\S{1,2048}\z/u', ltrim($path, '/')) === 1 ? ltrim($path, '/') : null;

        return [
            'subject' => Text::firstLine($alert->subject) ?? $fallback,
            'resolved' => Text::firstLine($alert->resolved) ?? $fallback,
            'lines' => array_slice(array_values(array_filter(array_map(Text::firstLine(...), $alert->lines), fn (?string $line) => $line !== null)), 0, self::LINES),
            'path' => $url($alert->path),
            'prompt' => $url($alert->prompt),
            'episode' => $alert->episode,
            'active_at' => $alert->activeAt === null ? null : Spyglass::stamp(Date::instance($alert->activeAt)),
        ];
    }

    protected function table(): Builder
    {
        return $this->spyglass->connection()->table(self::TABLE);
    }
}
