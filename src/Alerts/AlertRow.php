<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Support\Facades\Date;
use stdClass;

/**
 * A key of an alert condition as stored in `spyglass_alerts`, with the defaults for what an earlier version did not store.
 *
 * @internal
 *
 * @phpstan-type Recovery array{resolved: string, path: ?string, since: ?string, ok_since: string, closed_at: string, unsent: bool}
 * @phpstan-type Closing array{resolved: string, path: ?string, since: ?string, ok_since: string, closed_at: string, messages: array<string, list<string>>}
 * @phpstan-type StoredAlert array{subject: string, resolved: string, message: ?string, lines: list<string>, path: ?string, prompt: ?string, episode: ?string, active_at: ?string, severity: string, since: ?string, ok_since: ?string, recovered: list<Recovery>, messages: array<string, list<string>>, closing: list<Closing>, unknown?: true}
 */
final readonly class AlertRow
{
    /**
     * @param  StoredAlert  $alert
     * @param  array<string, string>  $notified  when each channel was last notified
     */
    public function __construct(
        public int $id,
        public string $condition,
        public string $key,
        public string $keyHash,
        public AlertStatus $status,
        public array $alert,
        public array $notified,
        public string $evaluatedAt,
    ) {}

    public static function from(stdClass $row): self
    {
        $alert = (array) json_decode($row->alert, true);
        $fallback = "{$row->condition}: {$row->key}";

        /** @var StoredAlert $alert */
        $alert = [
            ...['subject' => $fallback, 'resolved' => $fallback, 'message' => null, 'lines' => [], 'path' => null, 'prompt' => null, 'episode' => null, 'active_at' => null],
            ...['severity' => Severity::Immediate->value, 'since' => null, 'ok_since' => null, 'recovered' => [], 'messages' => [], 'closing' => []],
            ...$alert,
        ];

        return new self(
            (int) $row->id,
            $row->condition,
            $row->key,
            $row->key_hash,
            // 1.0 kept a key with a recovery still to send as `resolved`.
            AlertStatus::tryFrom($row->status) ?? AlertStatus::Closed,
            $alert,
            array_filter((array) json_decode($row->notified, true), is_string(...)),
            $row->evaluated_at,
        );
    }

    /**
     * Pending or failing: its condition is asked about it.
     */
    public function active(): bool
    {
        return $this->status !== AlertStatus::Closed;
    }

    /**
     * Whether a closed key is still needed: for the recoveries the digest has yet to report and the messages still to
     * mark as resolved, at most `Monitor::KEEP_CLOSED` hours, or for its cooldown.
     */
    public function needed(?int $cooldown): bool
    {
        return (($this->alert['recovered'] !== [] || $this->alert['closing'] !== []) && Date::parse($this->evaluatedAt, 'UTC')->gte(Date::now()->subHours(Monitor::KEEP_CLOSED)))
            || $this->cooling($cooldown);
    }

    /**
     * Whether a channel was notified of the key within `$cooldown` minutes.
     */
    public function cooling(?int $cooldown): bool
    {
        $last = $this->notifiedAt();

        return $cooldown !== null && $last !== null && ! self::elapsed($last, $cooldown);
    }

    public function notifiedAt(): ?string
    {
        return $this->notified === [] ? null : max($this->notified);
    }

    /**
     * In whole minutes of the runs, which start at any second of their minute.
     */
    public static function elapsed(string $since, int $minutes): bool
    {
        return Date::parse($since, 'UTC')->startOfMinute()->addMinutes($minutes)->lte(Date::now()->startOfMinute());
    }
}
