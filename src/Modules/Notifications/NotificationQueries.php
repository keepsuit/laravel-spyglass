<?php

namespace Keepsuit\Spyglass\Modules\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;

/**
 * Read side of the Notifications module. Every query is bounded. Datetimes are UTC strings, as stored.
 *
 * @internal
 *
 * @phpstan-type Filters array{outcome?: string, class?: string, channel?: string, recipient?: string, scope?: string, from?: CarbonInterface}
 * @phpstan-type CountFilters array{outcome?: string, class?: string, scope?: string}
 */
class NotificationQueries
{
    /** A column per outcome, in the order of `NotificationsModule::OUTCOMES`. */
    protected const string PER_OUTCOME = "sum(case when tag = 'sent' then count else 0 end) as sent, "
        ."sum(case when tag = 'failed' then count else 0 end) as failed, "
        ."sum(case when tag = 'skipped' then count else 0 end) as skipped";

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * A send with the columns of `sends()`.
     */
    public function send(int $id): ?object
    {
        return $this->sendsTable()->where('id', $id)->first();
    }

    /**
     * Recorded sends, newest first, as `NotificationsModule::row()` reads them.
     *
     * @param  Filters  $filters
     * @return Paginator<int, object>
     */
    public function sends(array $filters = [], int $perPage = 50, int $page = 1): Paginator
    {
        return $this->filter($this->sendsTable(), $filters)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->simplePaginate(max(1, min($perPage, 100)), page: $page);
    }

    /**
     * Sends per hour since `$from`, with `bucket` and a count per outcome. Exact: sends past the cap are counted too.
     *
     * @param  CountFilters  $filters
     * @return list<array<string, mixed>>
     */
    public function hourly(CarbonInterface $from, array $filters = []): array
    {
        return array_values($this->counts($from, $filters)
            ->select('bucket')
            ->selectRaw(self::PER_OUTCOME)
            ->groupBy('bucket')
            ->get()
            ->map(fn (object $row) => ['bucket' => (string) $row->bucket, ...$this->outcomes($row)])
            ->all());
    }

    /**
     * The classes sent the most since `$from`, with a count per outcome and `total`.
     *
     * @param  CountFilters  $filters
     * @return list<array<string, mixed>>
     */
    public function classes(CarbonInterface $from, array $filters = [], int $limit = 10): array
    {
        return array_values($this->counts($from, $filters)
            ->select('subject')
            ->selectRaw(self::PER_OUTCOME.', sum(count) as total')
            ->groupBy('subject')
            ->orderByDesc('total')
            ->orderBy('subject')
            ->limit(max(1, min($limit, 100)))
            ->get()
            ->map(fn (object $row) => ['class' => $row->subject === '' ? null : (string) $row->subject, ...$this->outcomes($row), 'total' => (int) $row->total])
            ->all());
    }

    /**
     * Scopes of the recorded sends, for filter suggestions.
     *
     * @return list<string>
     */
    public function scopes(int $limit = 100): array
    {
        return $this->distinct('scope', $limit);
    }

    /**
     * Classes of the counted sends, for filter suggestions.
     *
     * @return list<string>
     */
    public function classNames(int $limit = 100): array
    {
        return $this->distinct('subject', $limit);
    }

    /**
     * @param  Filters  $filters
     */
    protected function filter(Builder $query, array $filters): Builder
    {
        if (isset($filters['outcome'])) {
            $query->where('tag', $filters['outcome']);
        }

        if (isset($filters['class'])) {
            $query->where('fingerprint', NotificationsModule::fingerprint($filters['class']));
        }

        if (isset($filters['scope'])) {
            $query->where('scope', $filters['scope']);
        }

        // Matched in the stored body, encoded as the recorder encodes it: `!` escapes the wildcards. The `,` relies
        // on `channel` never being the body's last key.
        if (isset($filters['channel'])) {
            $this->contains($query, '"channel":'.json_encode($filters['channel'], NotificationsModule::JSON | JSON_THROW_ON_ERROR).',');
        }

        // Stored lowercase.
        if (isset($filters['recipient'])) {
            $this->contains($query, json_encode(strtolower($filters['recipient']), NotificationsModule::JSON | JSON_THROW_ON_ERROR));
        }

        if (isset($filters['from'])) {
            $query->where('recorded_at', '>=', Spyglass::stamp($filters['from']));
        }

        return $query;
    }

    protected function contains(Builder $query, string $text): void
    {
        $query->whereRaw("body like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text).'%']);
    }

    /**
     * @param  CountFilters  $filters
     */
    protected function counts(CarbonInterface $from, array $filters): Builder
    {
        return $this->spyglass->connection()->table(Buckets::TABLE)
            ->where('kind', NotificationsModule::KIND)
            ->where('scope', $filters['scope'] ?? '')
            ->when($filters['outcome'] ?? null, fn (Builder $query, string $outcome) => $query->where('tag', $outcome))
            ->when($filters['class'] ?? null, fn (Builder $query, string $class) => $query->where('subject', $class))
            ->where('bucket', '>=', Spyglass::utc($from));
    }

    /**
     * @return array{sent: int, failed: int, skipped: int}
     */
    protected function outcomes(object $row): array
    {
        return ['sent' => (int) data_get($row, 'sent'), 'failed' => (int) data_get($row, 'failed'), 'skipped' => (int) data_get($row, 'skipped')];
    }

    /**
     * @param  'scope'|'subject'  $column
     * @return list<string>
     */
    protected function distinct(string $column, int $limit): array
    {
        return array_values($this->spyglass->connection()->table(Buckets::TABLE)
            ->where('kind', NotificationsModule::KIND)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->limit(max(1, min($limit, 100)))
            ->pluck($column)
            ->map(fn ($value) => (string) $value)
            ->all());
    }

    protected function sendsTable(): Builder
    {
        return $this->spyglass->connection()->table(NotificationsModule::ENTRIES)
            ->select(['id', 'fingerprint', 'tag as outcome', 'message', 'body', 'recorded_at', 'source_type', 'source', 'source_id', 'scope', 'context'])
            ->where('kind', NotificationsModule::KIND);
    }
}
