<?php

namespace Keepsuit\Spyglass\Modules\HttpCalls;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Candidates;
use Keepsuit\Spyglass\Support\Sources;
use stdClass;

/**
 * Read side of the HTTP calls module. Every query is bounded. Datetimes are UTC strings, as stored.
 *
 * @internal
 *
 * @phpstan-type Filters array{signature?: string, status?: string, host?: string, scope?: string, from?: CarbonInterface}
 */
class HttpCallQueries
{
    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Where the failed calls of a call group were made, most frequent first, with exact counts: entries are throttled.
     *
     * @return array<int, stdClass> with `source_type`, `source`, `count` and `last_seen_at`
     */
    public function sources(string $signature, int $limit = 100): array
    {
        return app(Sources::class)->of('http-calls', $signature, $limit);
    }

    /**
     * A failed call with the columns of `calls()`.
     */
    public function call(int $id): ?object
    {
        return $this->callsTable()->where('id', $id)->first();
    }

    /**
     * Failed calls, newest first, as `HttpCallsModule::row()` reads them.
     *
     * @param  Filters  $filters
     * @return Paginator<int, object>
     */
    public function calls(array $filters = [], int $perPage = 50, int $page = 1): Paginator
    {
        return $this->filter($this->callsTable(), $filters)
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->simplePaginate(max(1, min($perPage, 100)), page: $page);
    }

    /**
     * Call groups with failed calls since `$since`: those among `$signatures`, and up to `$limit` others, latest first.
     * Each with `signature`, `status`, `message` (one of its calls), `count` and the `id` of its latest failed call.
     *
     * @param  list<string>  $signatures
     * @return list<object>
     */
    public function groups(CarbonInterface $since, array $signatures = [], int $limit = 100): array
    {
        return Candidates::of(
            fn (?array $keys) => $this->spyglass->connection()->table(HttpCallsModule::ENTRIES)
                ->select('signature', 'level as status')
                ->selectRaw('count(*) as count, max(id) as id, max(message) as message, max(recorded_at) as last_seen_at')
                ->where('kind', 'http-calls')
                ->where('recorded_at', '>=', Spyglass::stamp($since))
                ->when($keys !== null, fn (Builder $query) => $query->whereIn('signature', $keys))
                ->groupBy('signature', 'level'),
            $signatures,
            'signature',
            'last_seen_at',
            max(1, min($limit, 100)),
        );
    }

    /**
     * Recorded failed calls per hour and status since `$from`, as `Buckets::entries()`. Throttled: at most one a
     * minute per call group, scope and source.
     *
     * @param  Filters  $filters
     * @return list<array<string, mixed>>
     */
    public function hourly(CarbonInterface $from, array $filters = []): array
    {
        return Buckets::entries('http-calls', $from, fn (Builder $query) => $this->filter($query, $filters), by: 'level');
    }

    /**
     * Scopes of the failed calls, for filter suggestions.
     *
     * @return list<string>
     */
    public function scopes(int $limit = 100): array
    {
        return $this->distinct('scope', $limit);
    }

    /**
     * Statuses of the failed calls, for filter suggestions.
     *
     * @return list<string>
     */
    public function statuses(int $limit = 100): array
    {
        return $this->distinct('level', $limit);
    }

    /**
     * @param  Filters  $filters
     */
    protected function filter(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['signature'] ?? null, fn (Builder $query, string $signature) => $query->where('signature', $signature))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('level', $status))
            ->when($filters['scope'] ?? null, fn (Builder $query, string $scope) => $query->where('scope', $scope))
            // The host is stored only in the message, `{method} {host}{path}`: `!` escapes the wildcards it may hold.
            ->when($filters['host'] ?? null, fn (Builder $query, string $host) => $query->whereRaw("message like ? escape '!'", ['% '.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($host)).'/%']))
            ->when($filters['from'] ?? null, fn (Builder $query, CarbonInterface $from) => $query->where('recorded_at', '>=', Spyglass::stamp($from)));
    }

    /**
     * @param  'scope'|'level'  $column
     * @return list<string>
     */
    protected function distinct(string $column, int $limit): array
    {
        return array_values($this->spyglass->connection()->table(HttpCallsModule::ENTRIES)
            ->where('kind', 'http-calls')
            ->whereNotNull($column)
            ->distinct()
            ->orderBy($column)
            ->limit(max(1, min($limit, 100)))
            ->pluck($column)
            ->map(fn ($value) => (string) $value)
            ->all());
    }

    protected function callsTable(): Builder
    {
        return $this->spyglass->connection()->table(HttpCallsModule::ENTRIES)
            ->select(['id', 'signature', 'level as status', 'message as call', 'body', 'recorded_at as called_at', 'source_type', 'source', 'source_id', 'scope', 'context'])
            ->where('kind', 'http-calls');
    }
}
