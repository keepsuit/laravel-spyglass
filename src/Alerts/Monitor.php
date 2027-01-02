<?php

namespace Keepsuit\Spyglass\Alerts;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Query\Builder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Keepsuit\Spyglass\Support\Text;
use SensitiveParameter;
use stdClass;
use Throwable;

/**
 * A key is resolved after reading ok for `SETTLE` minutes, without a notification: the digest reports it, and a live
 * channel marks its message.
 *
 * @phpstan-import-type StoredAlert from AlertRow
 * @phpstan-import-type Closing from AlertRow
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

    /**
     * Seconds after which `prepare()` leaves the next conditions to a full run: a scheduler that does not overlap its
     * runs would skip the tasks of the next minute.
     */
    protected const int PREPARE_FOR = 10;

    /** Failures after which a channel waits for the next run: its timeouts would use up the time of the others. */
    protected const int GIVE_UP_AFTER = 3;

    /** Hours after which a key its condition no longer reports is forgotten. */
    protected const int FORGET_AFTER = 24;

    /** Hours a closed key is kept for its recoveries when no digest reports them. */
    public const int KEEP_CLOSED = 48;

    /** Minutes a failing key reads ok before it is resolved: a key flapping meanwhile stays one alert. */
    public const int SETTLE = 5;

    /** @var Collection<string, stdClass> */
    protected Collection $muted;

    protected ?CarbonInterface $deadline = null;

    protected bool $sends = true;

    protected bool $needsFullRun = false;

    /** @var array<string, int> keys that started failing by condition, also in the `prepare()` before this run */
    protected array $startedKeys = [];

    /** @var array<string, int> failures by channel, on this run */
    protected array $failures = [];

    public function __construct(protected Spyglass $spyglass)
    {
        $this->muted = new Collection;
    }

    /**
     * Minutes between two scheduled runs. An application that schedules the monitor itself runs it every minute.
     */
    protected static function interval(): int
    {
        $minutes = config('spyglass.schedule_monitor');

        return is_numeric($minutes) ? min(max((int) $minutes, 1), 30) : 1;
    }

    public static function cron(): string
    {
        $minutes = self::interval();

        return $minutes === 1 ? '* * * * *' : "*/{$minutes} * * * *";
    }

    /**
     * The longest gap between two runs, in seconds, that a grace period or a settling spans: one run can be missed.
     */
    public static function maxGap(): int
    {
        return self::interval() * 120 + 30;
    }

    /**
     * @param  array<string, int>  $startedKeys  what `prepare()` returned, for the run it left something to
     */
    public function run(array $startedKeys = []): void
    {
        $this->execute(true, $startedKeys);
    }

    /**
     * Evaluate and store the alerts without sending them: a run right after it sends them.
     *
     * @return array<string, int>|null the keys that started failing by condition, null when nothing is left to a run
     */
    public function prepare(): ?array
    {
        $this->execute(false, []);

        return $this->needsFullRun ? $this->startedKeys : null;
    }

    /**
     * @param  array<string, int>  $startedKeys
     */
    protected function execute(bool $sends, array $startedKeys): void
    {
        $this->sends = $sends;
        $this->needsFullRun = false;
        $this->startedKeys = $startedKeys;
        $channels = $this->channels();

        if ($channels === []) {
            return;
        }

        $this->deadline = Date::now()->addSeconds($sends ? self::SEND_FOR : self::PREPARE_FOR);
        $this->failures = [];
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
     * `env()` leaves the unset ones, or the unset parts of a route, null. A live channel replaces the mail, which is
     * left to the digest.
     *
     * @return array<string, mixed>
     */
    protected function channels(): array
    {
        $channels = array_filter((array) config('spyglass.alerts.channels', []), fn ($route) => filled($route) && array_filter((array) $route, blank(...)) === []);

        return Arr::first(array_keys($channels), fn (string $channel) => LiveChannel::find($channel) !== null) === null ? $channels : Arr::except($channels, 'mail');
    }

    /**
     * Null to run without a lock, false when another run holds it.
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
    protected function evaluate(#[SensitiveParameter] array $channels): void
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
                $this->interrupt($kept);
            }

            $this->prune([...array_keys($conditions), ...$kept], $age === null || $age > self::FORGET_AFTER * 3600);
            $pruned = true;
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not forget the alerts past their retention', $e);
        }

        try {
            app(Mutes::class)->prune();
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not forget the expired mutes', $e);
        }

        try {
            $this->muted = app(Mutes::class)->active();
        } catch (Throwable $e) {
            // A muted alert sent beats an alert lost.
            $this->spyglass->report('Spyglass could not read the muted alerts', $e);
        }

        foreach ($conditions as $id => $condition) {
            // Left as they are, not interrupted: the run that follows evaluates them.
            if (! $this->sends && $this->late()) {
                $this->needsFullRun = true;

                break;
            }

            try {
                $this->update($id, $condition, $channels);
            } catch (Throwable $e) {
                // If this fails too, `maxGap()` restarts them.
                try {
                    $this->interrupt([$id]);
                } catch (Throwable) {
                }

                $this->spyglass->report("Spyglass could not evaluate the {$id} alerts", $e);
            }
        }

        try {
            $this->resolve(array_keys($conditions), $channels);
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not mark the resolved alerts on the live channels', $e);
        }

        // Not after a failed prune: an outage still has to restamp the keys.
        if ($pruned) {
            $heartbeats->recordAlerts();
        }
    }

    /**
     * Before the evaluation, so a key back on this run is a new failure. After an outage longer than `FORGET_AFTER` the
     * keys are restamped instead: they are still open. The closed keys are forgotten by `update()`, which knows their
     * cooldown.
     *
     * @param  list<string>  $conditions  enabled
     */
    protected function prune(array $conditions, bool $outage): void
    {
        $this->closeLegacy();

        if ($outage) {
            // Neither a grace period nor a settling spans a gap.
            $this->interrupt($conditions);
            $this->table()->whereIn('condition', $conditions)->update(['evaluated_at' => Spyglass::stamp(Date::now())]);
        }

        $this->table()
            ->where(fn (Builder $query) => $query
                ->whereNotIn('condition', $conditions)
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', '!=', AlertStatus::Closed)
                    ->where('evaluated_at', '<', Spyglass::stamp(Date::now()->subHours(self::FORGET_AFTER)))))
            ->delete();
    }

    /**
     * 1.0 kept keys as `resolved` with a recovery still owed to a channel: the digest reports it instead.
     */
    public function closeLegacy(): void
    {
        // TODO: remove in 2.0.
        foreach ($this->table()->where('status', 'resolved')->get() as $legacy) {
            $alert = AlertRow::from($legacy)->alert;
            $at = Spyglass::stamp(Date::parse($legacy->evaluated_at, 'UTC'));
            $recovery = ['resolved' => $alert['resolved'], 'path' => $alert['path'], 'since' => null, 'ok_since' => $at, 'closed_at' => $at, 'unsent' => false];
            $this->table()->where('id', $legacy->id)->where('status', 'resolved')->update(['status' => AlertStatus::Closed, 'alert' => json_encode([...$alert, 'recovered' => [$recovery]]), 'evaluated_at' => Spyglass::stamp(Date::now())]);
        }
    }

    /**
     * @param  list<string>  $conditions
     */
    protected function interrupt(array $conditions): void
    {
        foreach ($this->table()->whereIn('condition', $conditions)->where('status', '!=', AlertStatus::Closed)->get() as $row) {
            $this->interruptKey(AlertRow::from($row));
        }
    }

    /**
     * A pending key starts its grace period anew once it fails again, and a settling key its settling.
     */
    protected function interruptKey(AlertRow $row): void
    {
        if ($row->status === AlertStatus::Pending) {
            // Without a cooldown to keep, it stays pending: once it reads ok, the digest still reports how long it failed.
            $this->change($row, $row->notified === []
                ? ['alert' => json_encode([...$row->alert, 'unknown' => true])]
                : ['status' => AlertStatus::Closed]);
        } elseif ($row->alert['ok_since'] !== null) {
            $this->change($row, ['alert' => json_encode([...$row->alert, 'ok_since' => null])]);
        }
    }

    /**
     * @param  string  $id  `{module}.{name}`
     * @param  array<string, mixed>  $channels
     */
    protected function update(string $id, Condition $condition, #[SensitiveParameter] array $channels): void
    {
        $rows = $this->rows($id);

        foreach ($rows as $key => $row) {
            if (! $row->active() && ! $row->needed($condition->cooldown)) {
                $rows->forget($key);

                try {
                    $this->forget($row);
                } catch (Throwable $e) {
                    $this->spyglass->report("Spyglass could not forget an alert of the {$id} condition", $e);
                }
            }
        }

        $open = array_values($rows->filter(fn (AlertRow $row) => $row->active())->keys()->map(strval(...))->all());
        $results = ($condition->evaluate)($open, Date::now()->subMinutes(self::WINDOW), self::LIMIT);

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

                    if ($row !== null && $row->active()) {
                        $this->recover($row, $condition);
                    }

                    continue;
                }

                $severity = $alert->severity ?? $condition->severity;
                $alert = $this->stored($alert, $severity, $id, $key);
                $stored = $row?->alert;
                $episode = $alert['episode'];
                $fresh = $row === null || ! $row->active()
                    || ($row->status === AlertStatus::Pending && (isset($row->alert['unknown']) || $this->gap($row)))
                    // Not to null: that is a resolution undone, with no occurrence since.
                    || ($episode !== null && $episode !== $row->alert['episode']);

                // Past the limit it stays unknown: a later run starts it.
                if ($fresh && ($this->startedKeys[$id] ?? 0) >= self::LIMIT) {
                    continue;
                }

                if ($fresh) {
                    $this->startedKeys[$id] = ($this->startedKeys[$id] ?? 0) + 1;
                }

                $rows->forget($key);
                // A key failing again keeps the recoveries the digest has yet to report.
                $alert['recovered'] = $stored['recovered'] ?? [];
                $alert['closing'] = $stored['closing'] ?? [];
                $alert['messages'] = $stored['messages'] ?? [];
                $notified = $row === null || ($fresh && $condition->cooldown === null) ? [] : $row->notified;
                // An alert stored before `since` existed started by its first notification at the latest.
                $alert['since'] = $fresh ? Spyglass::stamp(Date::now()) : ($stored['since'] ?? ($notified === [] ? Spyglass::stamp(Date::now()) : min($notified)));

                if (($fresh || $row->status === AlertStatus::Pending) && ! AlertRow::elapsed($alert['since'], $condition->grace)) {
                    $this->save($id, $key, AlertStatus::Pending, $alert, $notified);

                    continue;
                }

                if ($severity === Severity::Immediate) {
                    [$notified, $alert['messages']] = $this->notify($id, $key, $condition, $alert, $notified, $channels);
                }

                $this->save($id, $key, AlertStatus::Failing, $alert, $notified);
            } catch (Throwable $e) {
                // The next keys must still be told.
                $this->spyglass->report("Spyglass could not update an alert of the {$id} condition", $e);
            }
        }

        // Unknown on this run.
        foreach ($rows as $row) {
            if ($row->active()) {
                $this->interruptKey($row);
            }
        }
    }

    /**
     * @param  StoredAlert  $alert
     * @param  array<string, string>  $notified
     * @param  array<string, mixed>  $channels
     * @return array{array<string, string>, array<string, list<string>>} `$notified` and the messages of `$alert`, with the channels told
     */
    protected function notify(string $id, string $key, Condition $condition, array $alert, array $notified, #[SensitiveParameter] array $channels): array
    {
        $messages = $alert['messages'];
        $due = array_filter(Arr::map($channels, fn (mixed $route, string $channel) => $this->due($notified[$channel] ?? null, $alert, $condition)));

        if ($due === [] || $this->muted($id, sha1($key))) {
            return [$notified, $messages];
        }

        foreach ($due as $channel => $kind) {
            $sent = $this->send($channel, $channels[$channel], $id, $alert, $kind);

            if ($sent === false) {
                continue;
            }

            // At the send: an occurrence during a slow run is not news to it.
            $notified[$channel] = Spyglass::stamp(Date::now());

            // Events with a cooldown only stop happening: they are never resolved.
            if ($sent !== true && $condition->cooldown === null) {
                $messages[$channel][] = $sent;
            }
        }

        return [$notified, $messages];
    }

    /**
     * What to send now on a channel last notified at `$last`, null for nothing.
     *
     * @param  StoredAlert  $alert
     */
    protected function due(?string $last, array $alert, Condition $condition): ?NotificationKind
    {
        if ($last !== null && $condition->cooldown !== null && ! AlertRow::elapsed($last, $condition->cooldown)) {
            return null;
        }

        // Sent before this alert started: during a cooldown, which has expired since.
        if ($last === null || Date::parse($last, 'UTC')->lt(Date::parse($alert['since'], 'UTC'))) {
            return NotificationKind::Failing;
        }

        return $this->remind($last, $alert) ? NotificationKind::Reminder : null;
    }

    /**
     * A grace period or a settling never spans a run that skipped the key.
     */
    protected function gap(AlertRow $row): bool
    {
        return Date::parse($row->evaluatedAt, 'UTC')->lt(Date::now()->subSeconds(self::maxGap()));
    }

    /**
     * A failing key settles for `SETTLE` minutes first, a pending one closes at once.
     */
    protected function recover(AlertRow $row, Condition $condition): void
    {
        $alert = $row->alert;
        $now = Spyglass::stamp(Date::now());

        if ($row->status === AlertStatus::Failing) {
            if ($alert['ok_since'] === null || $this->gap($row)) {
                $this->change($row, ['alert' => json_encode([...$alert, 'ok_since' => $now]), 'evaluated_at' => $now]);

                return;
            }

            if (! AlertRow::elapsed($alert['ok_since'], self::SETTLE)) {
                $this->change($row, ['evaluated_at' => $now]);

                return;
            }
        }

        if ($condition->recovery) {
            // Bounded as the closed keys are, when no digest ever reports them.
            $kept = array_filter($alert['recovered'], fn (array $old) => Date::parse($old['closed_at'], 'UTC')->gte(Date::now()->subHours(self::KEEP_CLOSED)));
            $alert['recovered'] = [...array_values($kept), [
                'resolved' => $alert['resolved'],
                'path' => $alert['path'],
                'since' => $alert['since'],
                'ok_since' => $alert['ok_since'] ?? $now,
                'closed_at' => $now,
                'unsent' => $alert['severity'] === Severity::Immediate->value && $row->notified === [],
                'group' => $alert['group'],
            ]];
        }

        if ($alert['messages'] !== []) {
            // With what they say, as the key can fail again before they are marked.
            $alert['closing'][] = [...Arr::only($alert, ['resolved', 'path', 'since', 'messages']), 'ok_since' => $alert['ok_since'] ?? $now, 'closed_at' => $now];
            $alert['messages'] = [];
        }

        if ($alert['recovered'] !== [] || $alert['closing'] !== [] || $row->cooling($condition->cooldown)) {
            $this->change($row, ['status' => AlertStatus::Closed, 'alert' => json_encode($alert), 'evaluated_at' => $now]);
        } else {
            $this->forget($row);
        }
    }

    /**
     * Retried on the next runs while the channel fails or is not configured.
     *
     * @param  list<string>  $conditions
     * @param  array<string, mixed>  $channels
     */
    protected function resolve(array $conditions, #[SensitiveParameter] array $channels): void
    {
        foreach ($this->table()->whereIn('condition', $conditions)->get()->map(AlertRow::from(...)) as $row) {
            if ($row->alert['closing'] === []) {
                continue;
            }

            if (! $this->sends) {
                // Untouched, for the run that follows: cleared here, a failed write would lose them.
                $this->needsFullRun = $this->needsFullRun || $this->resolvable($row, $channels);

                continue;
            }

            if ($this->late()) {
                return;
            }

            try {
                // Before they are marked, else a database that then refuses the write has them marked on every run.
                $this->close($row, []);
                $left = [];

                foreach ($row->alert['closing'] as $closing) {
                    if ($this->expired($closing)) {
                        continue;
                    }

                    $messages = array_filter(Arr::map($closing['messages'], fn (array $messages, string $channel) => array_values(array_filter(
                        $messages,
                        fn (string $message) => ! isset($channels[$channel]) || ! $this->resolveMessage($channel, $channels[$channel], $message, $row->condition, [...$row->alert, ...$closing]),
                    ))));

                    if ($messages !== []) {
                        $left[] = [...$closing, 'messages' => $messages];
                    }
                }

                if ($left !== []) {
                    $this->close($row, $left);
                }
            } catch (Throwable $e) {
                // The next messages must still be marked.
                $this->spyglass->report("Spyglass could not update the resolved messages of the {$row->condition} condition", $e);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $channels
     */
    protected function resolvable(AlertRow $row, #[SensitiveParameter] array $channels): bool
    {
        return Arr::first($row->alert['closing'], fn (array $closing) => ! $this->expired($closing) && array_intersect_key($closing['messages'], $channels) !== []) !== null;
    }

    /**
     * @param  Closing  $closing
     */
    protected function expired(array $closing): bool
    {
        return Date::parse($closing['closed_at'], 'UTC')->lt(Date::now()->subHours(self::KEEP_CLOSED));
    }

    /**
     * @param  list<Closing>  $closing
     */
    protected function close(AlertRow $row, array $closing): void
    {
        $this->transaction(function () use ($row, $closing) {
            // Read again: the digest can have reported its recoveries meanwhile.
            $fresh = $this->table()->where('id', $row->id)->lockForUpdate()->first();

            if ($fresh !== null) {
                $this->change($row, ['alert' => json_encode([...AlertRow::from($fresh)->alert, 'closing' => $closing])]);
            }
        });
    }

    /**
     * Retried when the database is locked, as SQLite is by a concurrent writer.
     *
     * @param  Closure(): void  $callback
     */
    public function transaction(Closure $callback): void
    {
        $connection = $this->spyglass->connection();

        try {
            $connection->transaction($callback, 3);
        } catch (Throwable $e) {
            // Laravel leaves a transaction it could not commit open, and the next one could not start.
            if ($connection->transactionLevel() === 0 && $connection->getPdo()->inTransaction()) {
                $connection->getPdo()->rollBack();
            }

            throw $e;
        }
    }

    /**
     * True also when the chat refuses it, as for a message someone deleted.
     *
     * @param  StoredAlert  $alert
     */
    protected function resolveMessage(string $channel, #[SensitiveParameter] mixed $route, string $message, string $condition, array $alert): bool
    {
        if ($this->late() || $this->gaveUp($channel)) {
            return false;
        }

        try {
            LiveChannel::find($channel)?->resolve($route, $message, new AlertNotification($condition, $alert, NotificationKind::Resolved));

            return true;
        } catch (Throwable $e) {
            $this->failed($channel, $e);
            $this->spyglass->report("Spyglass could not mark an alert as resolved on the [{$channel}] channel", $e);

            return $this->refused($e);
        }
    }

    protected function forget(AlertRow $row): void
    {
        $this->table()->where('id', $row->id)->delete();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function change(AlertRow $row, array $values): void
    {
        $this->table()->where('id', $row->id)->update($values);
    }

    /**
     * Read again before a send: a key can be muted while a run evaluates.
     */
    protected function muted(string $id, string $keyHash): bool
    {
        if ($this->muted->has(Mutes::id($id, $keyHash))) {
            return true;
        }

        try {
            return app(Mutes::class)->muted($id, $keyHash);
        } catch (Throwable) {
            // The start of the run reported it.
            return false;
        }
    }

    /**
     * @return Collection<string, AlertRow>
     */
    protected function rows(string $condition): Collection
    {
        return $this->table()->where('condition', $condition)->get()->map(AlertRow::from(...))->keyBy('key');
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
     * A channel that throws must not keep the others from being told. Past the deadline, the next run sends instead:
     * the lock would run out first.
     *
     * @param  StoredAlert  $alert
     * @return bool|string whether it was sent, on a live channel the message
     */
    protected function send(string $channel, #[SensitiveParameter] mixed $route, string $condition, array $alert, NotificationKind $kind): bool|string
    {
        if (! $this->sends) {
            $this->needsFullRun = true;

            return false;
        }

        if ($this->late() || $this->gaveUp($channel)) {
            return false;
        }

        $notification = new AlertNotification($condition, $alert, $kind);

        try {
            if (($live = LiveChannel::find($channel)) !== null) {
                return $live->send($route, $notification);
            }

            (new AnonymousNotifiable)->route($channel, $route)->notifyNow($notification);

            return true;
        } catch (Throwable $e) {
            $this->failed($channel, $e);
            $this->spyglass->report("Spyglass could not send an alert on the [{$channel}] channel", $e);

            return false;
        }
    }

    /**
     * Not after a refusal: the channel answers, and can accept the next message.
     */
    protected function failed(string $channel, Throwable $e): void
    {
        if (! $this->refused($e)) {
            // A rate limit lasts past this run.
            $this->failures[$channel] = $e->getCode() === 429 ? self::GIVE_UP_AFTER : ($this->failures[$channel] ?? 0) + 1;
        }
    }

    protected function refused(Throwable $e): bool
    {
        return $e->getCode() >= 400 && $e->getCode() < 500 && $e->getCode() !== 429;
    }

    protected function gaveUp(string $channel): bool
    {
        return ($this->failures[$channel] ?? 0) >= self::GIVE_UP_AFTER;
    }

    protected function late(): bool
    {
        return $this->deadline !== null && Date::now()->gt($this->deadline);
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
     * Whatever the module did: only the first line of each text, so no trace reaches a channel, and only a path and a
     * prompt that fit in a URL.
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
            'message' => Text::firstLine($alert->message),
            'lines' => array_slice(array_values(array_filter(array_map(Text::firstLine(...), $alert->lines), fn (?string $line) => $line !== null)), 0, self::LINES),
            'path' => $url($alert->path),
            'prompt' => $url($alert->prompt),
            'episode' => $alert->episode,
            'active_at' => $alert->activeAt === null ? null : Spyglass::stamp(Date::instance($alert->activeAt)),
            'severity' => $severity->value,
            'since' => null,
            'ok_since' => null,
            'recovered' => [],
            'messages' => [],
            'closing' => [],
            'group' => $alert->group,
        ];
    }

    protected function table(): Builder
    {
        // On the primary: a message already marked on a stale replica would be marked again.
        return $this->spyglass->connection()->table(self::TABLE)->useWritePdo();
    }
}
