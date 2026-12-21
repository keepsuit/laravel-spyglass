<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Text;
use stdClass;
use Throwable;

/**
 * The daily digest, mailed to the `mail` route of `alerts.channels` when there is something to report: the alerts still
 * open, the events of the last 24 hours, the alerts resolved since the last digest and the number of muted keys.
 *
 * @internal
 *
 * @phpstan-import-type StoredAlert from Monitor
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

        $rows = $this->spyglass->connection()->table(Monitor::TABLE)
            ->whereIn('condition', array_keys($conditions))
            ->whereIn('status', [AlertStatus::Failing, AlertStatus::Closed])
            ->orderBy('condition')
            ->orderBy('id')
            ->get();
        $muted = app(Mutes::class)->active();

        $open = array_values($rows->where('status', AlertStatus::Failing->value)->map(function (stdClass $row) use ($muted) {
            /** @var StoredAlert $alert */
            $alert = json_decode($row->alert, true);

            return $alert['subject'].($muted->has(Mutes::id($row->condition, $row->key_hash)) ? ' (muted)' : '');
        })->all());

        $closed = $rows->where('status', AlertStatus::Closed->value);
        $resolved = array_values($closed->map(self::resolved(...))->all());

        $events = [];

        foreach ($conditions as $id => $condition) {
            try {
                array_push($events, ...($condition->events === null ? [] : ($condition->events)(Date::now()->subDay())));
            } catch (Throwable $e) {
                $this->spyglass->report("Spyglass could not read the {$id} events for the digest", $e);
            }
        }

        if ($open === [] && $events === [] && $resolved === []) {
            return false;
        }

        (new AnonymousNotifiable)->route('mail', $route)->notifyNow(new DigestNotification($open, $events, $resolved, $muted->count()));

        // Reported: the next digest lists only what resolves after this one.
        $this->spyglass->connection()->table(Monitor::TABLE)->whereIn('id', $closed->pluck('id')->all())->where('status', AlertStatus::Closed)->delete();

        return true;
    }

    /**
     * With how long it failed, and whether it was never sent: a key can recover within its grace period.
     */
    protected static function resolved(stdClass $row): string
    {
        /** @var StoredAlert $alert */
        $alert = json_decode($row->alert, true);
        $details = [];

        if (($alert['since'] ?? null) !== null && ($alert['ok_since'] ?? null) !== null) {
            $seconds = Date::parse($alert['since'], 'UTC')->diffInSeconds(Date::parse($alert['ok_since'], 'UTC'));
            $details[] = 'failed for '.Text::interval($seconds).' from '.Text::datetime($alert['since']);
        }

        if (($alert['severity'] ?? Severity::Immediate->value) === Severity::Immediate->value && json_decode($row->notified, true) === []) {
            $details[] = 'not notified';
        }

        return $alert['resolved'].($details === [] ? '' : ' ('.implode(', ', $details).')');
    }
}
