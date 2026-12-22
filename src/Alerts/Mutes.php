<?php

namespace Keepsuit\Spyglass\Alerts;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Spyglass;
use stdClass;

/**
 * Alert keys muted from the dashboard: still evaluated and listed, never sent on a channel.
 *
 * @internal
 */
class Mutes
{
    public const string TABLE = 'spyglass_alert_mutes';

    /** Hours by duration, null for forever. */
    public const array DURATIONS = ['24h' => 24, '7d' => 168, 'forever' => null];

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * The mutes not expired, keyed `{condition} {key_hash}`.
     *
     * @return Collection<string, stdClass>
     */
    public function active(): Collection
    {
        return $this->unexpired()
            ->orderBy('condition')
            ->orderBy('id')
            ->get()
            ->keyBy(fn (stdClass $mute) => self::id($mute->condition, $mute->key_hash));
    }

    public function muted(string $condition, string $keyHash): bool
    {
        // A replica can lag behind a mute just saved.
        return $this->unexpired()->useWritePdo()->where('condition', $condition)->where('key_hash', $keyHash)->exists();
    }

    public static function id(string $condition, string $keyHash): string
    {
        return "{$condition} {$keyHash}";
    }

    /**
     * @param  ?int  $hours  null for forever
     */
    public function mute(string $condition, string $key, ?int $hours, string $subject): void
    {
        $this->table()->upsert([
            'condition' => $condition,
            'key_hash' => sha1($key),
            'key' => $key,
            'subject' => $subject,
            'until' => $hours === null ? null : Spyglass::stamp(Date::now()->addHours($hours)),
            'created_at' => Spyglass::stamp(Date::now()),
        ], ['condition', 'key_hash'], ['subject', 'until', 'created_at']);
    }

    public function unmute(string $condition, string $keyHash): bool
    {
        return $this->table()->where('condition', $condition)->where('key_hash', $keyHash)->delete() > 0;
    }

    public function prune(): void
    {
        $this->table()->where('until', '<=', Spyglass::stamp(Date::now()))->delete();
    }

    protected function unexpired(): Builder
    {
        return $this->table()->where(fn (Builder $query) => $query->whereNull('until')->orWhere('until', '>', Spyglass::stamp(Date::now())));
    }

    protected function table(): Builder
    {
        return $this->spyglass->connection()->table(self::TABLE);
    }
}
