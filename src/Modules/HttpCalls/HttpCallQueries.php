<?php

namespace Keepsuit\Spyglass\Modules\HttpCalls;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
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
 * @phpstan-type Filters array{fingerprint?: string, status?: string, host?: string, scope?: string, from?: CarbonInterface}
 */
class HttpCallQueries
{
    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Where the failed calls of a call group were made, most frequent first, with exact counts: entries are throttled.
     *
     * @return array<int, stdClass> with `source_type`, `source`, `count` and `last_seen_at`
     */
    public function sources(string $fingerprint, int $limit = 100): array
    {
        return app(Sources::class)->of('http-calls', $fingerprint, $limit);
    }

    /**
     * A failed call with the columns of `calls()`.
     */
    public function call(int $id): ?object
    {
        return $this->callsTable()->where('id', $id)->first();
    }

    /**
     * The id of the failed call stored with each of `$refs`, by ref.
     *
     * @param  list<string>  $refs
     * @return array<string, int>
     */
    public function idsByRef(array $refs): array
    {
        return $refs === [] ? [] : $this->spyglass->connection()->table(HttpCallsModule::ENTRIES)
            ->where('kind', 'http-calls')
            ->whereIn('ref', array_slice(array_values(array_unique($refs)), 0, 100))
            ->pluck('id', 'ref')
            ->map(fn ($id) => (int) $id)
            ->all();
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
     * Call groups with failed calls since `$since`: those among `$fingerprints`, and up to `$limit` others, latest first,
     * with a failed call in the last `Candidates::RECENT` minutes and kept by `$candidate`. Each with `fingerprint`,
     * `status`, `message` (one of its calls), `minutes` with a failed call, `recent` (those of the last
     * `Candidates::RECENT` minutes) and the `id` of its latest failed call. Calls are stored at most once a minute per call
     * group, scope and source, so minutes are counted, not calls.
     *
     * @param  list<string>  $fingerprints
     * @param  Closure(object): bool  $candidate
     * @return list<object>
     */
    public function groups(CarbonInterface $since, array $fingerprints, int $limit, Closure $candidate): array
    {
        $recent = Spyglass::stamp(Date::now()->subMinutes(Candidates::RECENT));
        $minute = Buckets::truncate('recorded_at', 'minute');

        return Candidates::of(
            fn (?array $keys) => $this->spyglass->connection()->table(HttpCallsModule::ENTRIES)
                ->select('fingerprint', 'tag as status')
                ->selectRaw("count(distinct {$minute}) as minutes, max(id) as id, max(message) as message, max(recorded_at) as last_seen_at")
                ->selectRaw("count(distinct case when recorded_at >= ? then {$minute} end) as recent", [$recent])
                ->where('kind', 'http-calls')
                ->where('recorded_at', '>=', Spyglass::stamp($since))
                ->when($keys !== null, fn (Builder $query) => $query->whereIn('fingerprint', $keys), fn (Builder $query) => $query->havingRaw('max(recorded_at) >= ?', [$recent]))
                ->groupBy('fingerprint', 'tag'),
            $fingerprints,
            'fingerprint',
            'last_seen_at',
            max(1, min($limit, 100)),
            $candidate,
        );
    }

    /**
     * Minutes with failed calls since `$since` per call group, most first, with `fingerprint`, `status`, `message` (one
     * of its calls) and `minutes`.
     *
     * @return list<object>
     */
    public function minutes(CarbonInterface $since): array
    {
        $minute = Buckets::truncate('recorded_at', 'minute');

        return array_values($this->spyglass->connection()->table(HttpCallsModule::ENTRIES)
            ->select('fingerprint', 'tag as status')
            ->selectRaw("count(distinct {$minute}) as minutes, max(message) as message")
            ->where('kind', 'http-calls')
            ->where('recorded_at', '>=', Spyglass::stamp($since))
            ->groupBy('fingerprint', 'tag')
            ->orderByDesc('minutes')
            ->orderBy('fingerprint')
            ->get()
            ->all());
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
        return Buckets::entries('http-calls', $from, fn (Builder $query) => $this->filter($query, $filters), by: 'tag');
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
        return $this->distinct('tag', $limit);
    }

    /**
     * @param  Filters  $filters
     */
    protected function filter(Builder $query, array $filters): Builder
    {
        // `isset`, not truthiness: `'0'` is a valid value.
        if (isset($filters['fingerprint'])) {
            $query->where('fingerprint', $filters['fingerprint']);
        }

        if (isset($filters['status'])) {
            $query->where('tag', $filters['status']);
        }

        if (isset($filters['scope'])) {
            $query->where('scope', $filters['scope']);
        }

        // The host is stored only in the message, `{method} {host}{path}`: `!` escapes the wildcards it may hold.
        if (isset($filters['host'])) {
            $query->whereRaw("message like ? escape '!'", ['% '.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($filters['host'])).'/%']);
        }

        if (isset($filters['from'])) {
            $query->where('recorded_at', '>=', Spyglass::stamp($filters['from']));
        }

        return $query;
    }

    /**
     * @param  'scope'|'tag'  $column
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
            ->select(['id', 'fingerprint', 'tag as status', 'message as call', 'body', 'recorded_at as called_at', 'source_type', 'source', 'source_id', 'ref', 'scope', 'context'])
            ->where('kind', 'http-calls');
    }
}
