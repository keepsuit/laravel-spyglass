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
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Support\Text;
use stdClass;
use Throwable;

/**
 * Evaluates the alert conditions of the enabled modules and notifies the `alerts.channels` of an immediate alert once
 * its key has failed for its grace period, and again after `alerts.remind_after` hours, unless the key is muted. A key
 * is resolved after reading ok for `SETTLE` minutes, without a notification: the digest reports it. A condition is
 * stored as `{module}.{name}`.
 *
 * @phpstan-type StoredAlert array{subject: string, resolved: string, lines: list<string>, path: ?string, prompt: ?string, episode: ?string, active_at: ?string, severity?: string, since?: ?string, ok_since?: ?string}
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

    /** Seconds within which the next run continues a pending or settling key: about two runs. Later, it starts anew. */
    protected const int CONFIRM_WITHIN = 150;

    /** Minutes a failing key reads ok before it is resolved: a key flapping meanwhile stays one alert. */
    public const int SETTLE = 5;

    /** @var Collection<string, stdClass> */
    protected Collection $muted;

    protected ?CarbonInterface $deadline = null;

    public function __construct(protected Spyglass $spyglass)
    {
        $this->muted = new Collection;
    }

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
     * The configured channels with a route, which every immediate alert goes to: `env()` leaves the unset ones null.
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
        [$conditions, $failures] = app(Modules::class)->conditions();
        $failed = array_map(fn (string $module) => "{$module}.", array_keys($failures));

        foreach ($failures as $module => $e) {
            $this->spyglass->report("Spyglass could not read the alert conditions of the {$module} module", $e);
        }

        $heartbeats = app(Heartbeats::class);
        $pruned = false;

        try {
            $age = $heartbeats->alertsAge();
            // Its alerts are kept as unknown: the prune would forget them.
            $kept = $failed === [] ? [] : array_values($this->table()->distinct()->pluck('condition')
                ->filter(fn (string $condition) => Str::startsWith($condition, $failed))
                ->all());

            if ($kept !== []) {
                $this->unknown($kept);
            }

            $this->prune([...array_keys($conditions), ...$kept], $age === null || $age > self::FORGET_AFTER * 3600);
            $pruned = true;
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not forget the alerts past their retention', $e);
        }

        try {
            $this->muted = app(Mutes::class)->active();
        } catch (Throwable $e) {
            // A muted alert sent beats an alert lost.
            $this->spyglass->report('Spyglass could not read the muted alerts', $e);
        }

        foreach ($conditions as $id => $condition) {
            try {
                $this->update($id, $condition, $channels);
            } catch (Throwable $e) {
                // If this fails too, `CONFIRM_WITHIN` restarts them.
                try {
                    $this->unknown([$id]);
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
     * Before the evaluation, so a key back on this run is a new failure. After an outage longer than `FORGET_AFTER`
     * the keys are restamped instead: they are still open, and their retention restarts from this run. A closed key
     * is kept until the digest reports it, at most twice as long.
     *
     * @param  list<string>  $conditions  enabled
     */
    protected function prune(array $conditions, bool $outage): void
    {
        if ($outage) {
            // Neither a grace period nor a settling spans a gap.
            $this->unknown($conditions);
            $this->table()->whereIn('condition', $conditions)->update(['evaluated_at' => Spyglass::stamp(Date::now())]);
        }

        $this->table()
            ->where(fn (Builder $query) => $query
                ->whereNotIn('condition', $conditions)
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', '!=', AlertStatus::Closed)
                    ->where('evaluated_at', '<', Spyglass::stamp(Date::now()->subHours(self::FORGET_AFTER))))
                ->orWhere('evaluated_at', '<', Spyglass::stamp(Date::now()->subHours(self::FORGET_AFTER * 2))))
            ->delete();

        app(Mutes::class)->prune();
    }

    /**
     * Keys read as unknown: a pending key starts its grace period anew, and a settling key its settling.
     *
     * @param  list<string>  $conditions
     */
    protected function unknown(array $conditions): void
    {
        $this->table()->whereIn('condition', $conditions)->where('status', AlertStatus::Pending)->delete();

        foreach ($this->table()->whereIn('condition', $conditions)->where('status', AlertStatus::Failing)->get() as $row) {
            $this->unsettle($row);
        }
    }

    protected function unsettle(stdClass $row): void
    {
        /** @var StoredAlert $alert */
        $alert = json_decode($row->alert, true);

        if (($alert['ok_since'] ?? null) !== null) {
            $this->table()->where('id', $row->id)->update(['alert' => json_encode([...$alert, 'ok_since' => null])]);
        }
    }

    /**
     * @param  string  $id  `{module}.{name}`
     * @param  array<string, mixed>  $channels
     */
    protected function update(string $id, Condition $condition, array $channels): void
    {
        $rows = $this->rows($id);
        $open = array_values($rows->filter(fn (stdClass $row) => self::open($row))->keys()->map(strval(...))->all());
        $results = ($condition->evaluate)($open, Date::now()->subMinutes(self::WINDOW), self::LIMIT);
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

                    if ($row !== null && self::open($row)) {
                        $this->recover($row, $condition);
                    }

                    continue;
                }

                $severity = $alert->severity ?? $condition->severity;
                $alert = $this->stored($alert, $severity, $id, $key);
                /** @var StoredAlert|null $stored */
                $stored = $row === null ? null : json_decode($row->alert, true);
                $episode = $alert['episode'];
                // A closed key failing again is a new alert.
                $fresh = $row === null || ! self::open($row)
                    || ($row->status === AlertStatus::Pending->value && $this->gap($row))
                    // Not to null: that is a resolution undone, with no occurrence since.
                    || ($episode !== null && $episode !== ($stored['episode'] ?? null));

                // Past the limit it stays unknown: a later run starts it.
                if ($fresh && ++$started > self::LIMIT) {
                    continue;
                }

                $rows->forget($key);
                $alert['since'] = $fresh ? Spyglass::stamp(Date::now()) : ($stored['since'] ?? Spyglass::stamp(Date::now()));

                if (($fresh || $row->status === AlertStatus::Pending->value) && ! $this->elapsed($alert['since'], $condition->grace)) {
                    $this->save($id, $key, AlertStatus::Pending, $alert, []);

                    continue;
                }

                /** @var array<string, string> $notified */
                $notified = $fresh ? [] : (array) json_decode($row->notified, true);

                if ($severity === Severity::Immediate && ! $this->muted->has(Mutes::id($id, sha1($key)))) {
                    foreach ($channels as $channel => $route) {
                        $last = $notified[$channel] ?? null;

                        if (($last === null || $this->remind($last, $alert)) && $this->send($channel, $route, $alert, $last === null ? NotificationKind::Failing : NotificationKind::Reminder)) {
                            // At the send: an occurrence during a slow run is not news to it.
                            $notified[$channel] = Spyglass::stamp(Date::now());
                        }
                    }
                }

                $this->save($id, $key, AlertStatus::Failing, $alert, $notified);
            } catch (Throwable $e) {
                // The next keys must still be told.
                $this->spyglass->report("Spyglass could not update an alert of the {$id} condition", $e);
            }
        }

        // Unknown on this run.
        foreach ($rows as $row) {
            if ($row->status === AlertStatus::Pending->value) {
                $this->table()->where('id', $row->id)->delete();
            } elseif ($row->status === AlertStatus::Failing->value) {
                $this->unsettle($row);
            }
        }
    }

    protected static function open(stdClass $row): bool
    {
        return in_array($row->status, [AlertStatus::Pending->value, AlertStatus::Failing->value], true);
    }

    /**
     * Whether the run before this one skipped the key: a grace period or a settling never spans a gap.
     */
    protected function gap(stdClass $row): bool
    {
        return Date::parse($row->evaluated_at, 'UTC')->lt(Date::now()->subSeconds(self::CONFIRM_WITHIN));
    }

    /**
     * In whole minutes of the runs, which start at any second of their minute.
     */
    protected function elapsed(string $since, int $minutes): bool
    {
        return Date::parse($since, 'UTC')->startOfMinute()->addMinutes($minutes)->lte(Date::now()->startOfMinute());
    }

    /**
     * A pending key is forgotten: nothing was sent. A failing key settles for `SETTLE` minutes, then closes, kept for
     * the digest, or is forgotten when its condition counts events.
     */
    protected function recover(stdClass $row, Condition $condition): void
    {
        if ($row->status === AlertStatus::Pending->value) {
            $this->table()->where('id', $row->id)->delete();

            return;
        }

        /** @var StoredAlert $alert */
        $alert = json_decode($row->alert, true);
        $now = Spyglass::stamp(Date::now());

        if (($alert['ok_since'] ?? null) === null || $this->gap($row)) {
            $this->table()->where('id', $row->id)->update(['alert' => json_encode([...$alert, 'ok_since' => $now]), 'evaluated_at' => $now]);
        } elseif (! $this->elapsed($alert['ok_since'], self::SETTLE)) {
            $this->table()->where('id', $row->id)->update(['evaluated_at' => $now]);
        } elseif ($condition->recovery) {
            $this->table()->where('id', $row->id)->update(['status' => AlertStatus::Closed, 'evaluated_at' => $now]);
        } else {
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
    protected function stored(Alert $alert, Severity $severity, string $id, string $key): array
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
            'severity' => $severity->value,
            'since' => null,
            'ok_since' => null,
        ];
    }

    protected function table(): Builder
    {
        return $this->spyglass->connection()->table(self::TABLE);
    }
}
