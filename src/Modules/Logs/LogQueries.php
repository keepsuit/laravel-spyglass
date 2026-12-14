<?php

namespace Keepsuit\Spyglass\Modules\Logs;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Candidates;
use Keepsuit\Spyglass\Support\Sources;
use stdClass;

/**
 * Read side of the logs module. Every query is bounded. Datetimes are UTC strings, as stored.
 *
 * @internal
 */
class LogQueries
{
    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Where a message came from, most frequent first, with exact counts: entries are throttled.
     * `$message` is the message as stored.
     *
     * @return array<int, stdClass> with `source_type`, `source`, `count` and `last_seen_at`
     */
    public function sources(string $level, string $message, int $limit = 100): array
    {
        return app(Sources::class)->of('log', LogsModule::signature($level, $message), $limit);
    }

    /**
     * An entry with the columns of `entries()`.
     */
    public function entry(int $id): ?object
    {
        return $this->entriesTable()->where('id', $id)->first();
    }

    /**
     * Entries, newest first. `log_context` is JSON cut at 4096 characters, so it may not decode.
     *
     * @param  array{level?: string, levels?: list<string>, scope?: string, from?: CarbonInterface, to?: CarbonInterface}  $filters
     * @return Paginator<int, object>
     */
    public function entries(array $filters = [], int $perPage = 50, int $page = 1): Paginator
    {
        return $this->entriesTable()
            ->where(self::columns($filters))
            ->when(isset($filters['levels']), fn (Builder $query) => $query->whereIn('tag', $filters['levels'] ?? []))
            // Whole seconds at both ends: `to` takes in the milliseconds of its second.
            ->when($filters['from'] ?? null, fn (Builder $query, CarbonInterface $from) => $query->where('recorded_at', '>=', Spyglass::stamp($from->copy()->startOfSecond())))
            ->when($filters['to'] ?? null, fn (Builder $query, CarbonInterface $to) => $query->where('recorded_at', '<', Spyglass::stamp($to->copy()->startOfSecond()->addSecond())))
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->simplePaginate(max(1, min($perPage, 100)), page: $page);
    }

    /**
     * Messages logged at one of `$levels` since `$since`, by fingerprint: those among `$fingerprints`, and up to `$limit`
     * others, latest first. Each with `level`, `message`, `count` and the `id` of its latest entry.
     *
     * @param  list<string>  $levels
     * @param  list<string>  $fingerprints
     * @return list<object>
     */
    public function messages(array $levels, CarbonInterface $since, array $fingerprints = [], int $limit = 100): array
    {
        return Candidates::of(
            fn (?array $keys) => $this->spyglass->connection()->table(LogsModule::ENTRIES)
                ->select('signature as fingerprint', 'tag as level')
                ->selectRaw('count(*) as count, max(id) as id, max(message) as message, max(recorded_at) as last_seen_at')
                ->where('kind', 'log')
                ->whereIn('tag', $levels)
                ->where('recorded_at', '>=', Spyglass::stamp($since))
                ->when($keys !== null, fn (Builder $query) => $query->whereIn('signature', $keys))
                ->groupBy('signature', 'tag'),
            $fingerprints,
            'fingerprint',
            'last_seen_at',
            max(1, min($limit, 100)),
        );
    }

    /**
     * Recorded entries per hour and level since `$from`, as `Buckets::entries()`. Throttled: at most one a
     * minute per message, scope and source.
     *
     * @param  array{level?: string, scope?: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function hourly(CarbonInterface $from, array $filters = []): array
    {
        return Buckets::entries('log', $from, fn (Builder $query) => $query->where(self::columns($filters)), by: 'tag');
    }

    /**
     * Scopes of the entries, for filter suggestions.
     *
     * @return list<string>
     */
    public function scopes(int $limit = 100): array
    {
        return array_values($this->spyglass->connection()->table(LogsModule::ENTRIES)
            ->where('kind', 'log')
            ->whereNotNull('scope')
            ->distinct()
            ->orderBy('scope')
            ->limit(max(1, min($limit, 100)))
            ->pluck('scope')
            ->map(fn ($scope) => (string) $scope)
            ->all());
    }

    /**
     * The `level` and `scope` filters as columns: the level is the tag.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    protected static function columns(array $filters): array
    {
        return collect($filters)->only(['level', 'scope'])->mapWithKeys(fn ($value, string $key) => [$key === 'level' ? 'tag' : $key => $value])->all();
    }

    protected function entriesTable(): Builder
    {
        return $this->spyglass->connection()->table(LogsModule::ENTRIES)
            ->select(['id', 'tag as level', 'message', 'body as log_context', 'recorded_at as logged_at', 'source_type', 'source', 'source_id', 'scope', 'context'])
            ->where('kind', 'log');
    }
}
