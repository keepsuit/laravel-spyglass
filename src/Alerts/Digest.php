<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Text;
use Throwable;

/**
 * The daily digest, mailed to the `mail` route of `alerts.channels` when there is something to report: the alerts still
 * open, the events of the last 24 hours, the alerts resolved since the last digest and the number of muted keys.
 *
 * @internal
 *
 * @phpstan-import-type Recovery from AlertRow
 * @phpstan-import-type DigestRow from DigestNotification
 */
class Digest
{
    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Whether a digest was sent.
     */
    public function send(): bool
    {
        $route = config('spyglass.alerts.channels.mail');

        // Its own failures must not feed the exceptions and logs it reports.
        return filled($route) && $this->spyglass->ignore(fn () => $this->sendTo($route));
    }

    protected function sendTo(mixed $route): bool
    {
        [$conditions, $failures] = app(Modules::class)->conditions();

        foreach ($failures as $module => $e) {
            $this->spyglass->report("Spyglass could not read the alert conditions of the {$module} module", $e);
        }

        try {
            app(Monitor::class)->closeLegacy();
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not close the alerts resolved by 1.0', $e);
        }

        // On the primary: a replica can still miss the keys `closeLegacy()` just closed.
        $rows = $this->spyglass->connection()->table(Monitor::TABLE)
            ->useWritePdo()
            ->whereIn('condition', array_keys($conditions))
            ->orderBy('condition')
            ->orderBy('id')
            ->get()
            ->map(AlertRow::from(...));

        try {
            $muted = app(Mutes::class)->active();
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not read the muted alerts', $e);
            $muted = new Collection;
        }

        $open = [];
        $resolved = [];
        /** @var array<int, list<string>> $reported closed_at of the recoveries, by row */
        $reported = [];

        foreach ($rows as $row) {
            $alert = $row->alert;

            if ($row->status === AlertStatus::Failing) {
                $open[] = self::row($alert['subject'], $alert['path'], array_filter([
                    $alert['since'] === null ? null : 'since '.self::time($alert['since']),
                    $muted->has(Mutes::id($row->condition, $row->keyHash)) ? 'muted' : null,
                ]));
            }

            if ($alert['recovered'] !== []) {
                $resolved[] = self::resolved($alert['recovered']);
                $reported[$row->id] = array_column($alert['recovered'], 'closed_at');
            }
        }

        $counts = [];

        foreach ($conditions as $id => $condition) {
            try {
                array_push($counts, ...($condition->counts === null ? [] : ($condition->counts)(Date::now()->subDay())));
            } catch (Throwable $e) {
                $this->spyglass->report("Spyglass could not read the {$id} counts for the digest", $e);
            }
        }

        if ($open === [] && $counts === [] && $resolved === []) {
            return false;
        }

        (new AnonymousNotifiable)->route('mail', $route)->notifyNow(new DigestNotification($open, $counts, $resolved, $muted->count()));

        // Sent: a key left over is reported again by the next digest, never a reason to fail.
        foreach ($reported as $id => $closedAt) {
            try {
                $this->forget($id, $closedAt, $conditions);
            } catch (Throwable $e) {
                $this->spyglass->report('Spyglass could not forget a recovery the digest reported', $e);
                $connection = $this->spyglass->connection();

                // Laravel leaves a transaction it could not commit open, and the next key could not start its own.
                if ($connection->transactionLevel() === 0 && $connection->getPdo()->inTransaction()) {
                    $connection->getPdo()->rollBack();
                }
            }
        }

        return true;
    }

    /**
     * Removes the recoveries reported, not one closed since the digest read them, and then a closed key left with none.
     *
     * @param  list<string>  $closedAt
     * @param  array<string, Condition>  $conditions
     */
    protected function forget(int $id, array $closedAt, array $conditions): void
    {
        $connection = $this->spyglass->connection();

        // Retried when the database is locked, as SQLite is by a concurrent writer.
        $connection->transaction(function () use ($connection, $id, $closedAt, $conditions) {
            $row = $connection->table(Monitor::TABLE)->where('id', $id)->lockForUpdate()->first();

            if ($row === null) {
                return;
            }

            $row = AlertRow::from($row);
            $left = array_values(array_filter($row->alert['recovered'], fn (array $recovery) => ! in_array($recovery['closed_at'], $closedAt, true)));

            if (! $row->active() && $left === [] && $row->alert['messages'] === [] && ! $row->cooling($conditions[$row->condition]->cooldown)) {
                $connection->table(Monitor::TABLE)->where('id', $id)->delete();
            } else {
                $connection->table(Monitor::TABLE)->where('id', $id)->update(['alert' => json_encode([...$row->alert, 'recovered' => $left])]);
            }
        }, 3);
    }

    /**
     * One line per key, however many times it recovered: how long it failed, and whether it was never sent, as a key can
     * recover within its grace period.
     *
     * @param  non-empty-list<Recovery>  $recoveries  oldest first
     * @return DigestRow
     */
    protected static function resolved(array $recoveries): array
    {
        $times = count($recoveries);
        $details = $times > 1 ? ["{$times} times"] : [];
        $timed = array_values(array_filter($recoveries, fn (array $recovery) => $recovery['since'] !== null));

        if ($timed !== []) {
            $seconds = array_sum(array_map(fn (array $recovery) => Date::parse($recovery['since'], 'UTC')->diffInSeconds(Date::parse($recovery['ok_since'], 'UTC')), $timed));
            $details[] = 'failed for '.Text::interval($seconds).($times > 1 ? ' in total, first' : '').' from '.self::time($timed[0]['since']);
        }

        $unsent = count(array_filter($recoveries, fn (array $recovery) => $recovery['unsent']));

        if ($unsent > 0) {
            $details[] = $unsent === $times ? 'not notified' : "{$unsent} not notified";
        }

        return self::row($recoveries[$times - 1]['resolved'], $recoveries[$times - 1]['path'] ?? null, $details);
    }

    /**
     * @param  array<string>  $details
     * @return DigestRow
     */
    protected static function row(string $title, ?string $path, array $details): array
    {
        return ['title' => $title, 'note' => $details === [] ? null : implode(', ', $details), 'path' => $path];
    }

    /**
     * In the timezone of the digest.
     */
    public static function time(string $utc): string
    {
        $timezone = config('spyglass.alerts.digest.timezone') ?? config('app.timezone');

        return Date::parse($utc, 'UTC')->setTimezone((string) $timezone)->format('M j, H:i T');
    }
}
