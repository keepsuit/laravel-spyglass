<?php

namespace Keepsuit\Spyglass\Modules\Exceptions;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Candidates;
use Keepsuit\Spyglass\Support\Sources;
use stdClass;

/**
 * Read side of the exceptions module. Every query is bounded. Datetimes are UTC strings, as stored.
 *
 * @internal
 */
class ExceptionQueries
{
    /** Seconds since the last occurrence within which a group is always ongoing. */
    public const int MIN_ONGOING_SECONDS = 300;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Groups by `$sort` (column, descending), then last seen first. A group is resolved until an occurrence newer than `resolved_at`: occurrences
     * are stored after the end of their request or job, so storing one cannot tell whether it is newer.
     *
     * With a scope, `count`, `first_seen_at`, `last_seen_at` and `message` come from the occurrences of that scope, which are throttled:
     * the count is a lower bound. The status stays the group's, across scopes. `interval` and `ongoing` as `withIntervalAndOngoing()`.
     *
     * @param  array{status?: 'resolved'|'unresolved', class?: string, scope?: string, from?: CarbonInterface}  $filters  `from` on the last seen
     * @param  array{string, bool}|null  $sort  only trusted columns
     * @return Paginator<int, object>
     */
    public function groups(array $filters = [], int $perPage = 25, int $page = 1, ?array $sort = null): Paginator
    {
        // `isset`, not truthiness: '0' is a valid class or scope filter.
        $scope = $filters['scope'] ?? null;
        $table = $scope === null ? ExceptionsModule::GROUPS : 'scoped';
        $groups = $this->groupsTable()
            ->when($scope !== null, fn (Builder $query) => $query
                ->joinSub($this->scoped((string) $scope)
                    ->select('fingerprint')
                    ->selectRaw('count(*) as count, min(recorded_at) as first_seen_at, max(recorded_at) as last_seen_at')
                    ->groupBy('fingerprint'), 'scoped', 'scoped.fingerprint', '=', ExceptionsModule::GROUPS.'.fingerprint')
                ->addSelect(['scoped.count as scoped_count', 'scoped.first_seen_at as scoped_first_seen_at', 'scoped.last_seen_at as scoped_last_seen_at']))
            ->when(($filters['status'] ?? null) === 'unresolved', fn (Builder $query) => $this->whereUnresolved($query))
            ->when(($filters['status'] ?? null) === 'resolved', fn (Builder $query) => $this->whereResolved($query))
            ->when(isset($filters['class']), fn (Builder $query) => $query->where(ExceptionsModule::GROUPS.'.tag', $filters['class'] ?? null))
            ->when($filters['from'] ?? null, fn (Builder $query, CarbonInterface $from) => $query->where("{$table}.last_seen_at", '>=', Spyglass::stamp($from)))
            ->when($sort, fn (Builder $query, array $sort) => $query->orderBy("{$table}.{$sort[0]}", $sort[1] ? 'desc' : 'asc'))
            ->orderByDesc("{$table}.last_seen_at")
            ->orderByDesc(ExceptionsModule::GROUPS.'.id')
            ->simplePaginate($this->clamp($perPage), page: $page);

        foreach ($groups->items() as $group) {
            $this->withLocation($group);
            $this->withStatus($group);

            if ($scope !== null) {
                $this->withScope($group, [
                    'count' => data_get($group, 'scoped_count'),
                    'first_seen_at' => data_get($group, 'scoped_first_seen_at'),
                    'last_seen_at' => data_get($group, 'scoped_last_seen_at'),
                ], $scope);
            }

            $this->withIntervalAndOngoing($group);
        }

        return $groups;
    }

    /**
     * `resolved_at` is null when the group is not resolved, as in `groups()`. With a scope, as in `groups()`: a group
     * without occurrences in it has a count of 0.
     */
    public function group(string $fingerprint, ?string $scope = null): ?object
    {
        $group = $this->groupsTable()->where('fingerprint', $fingerprint)->first();

        if ($group === null) {
            return null;
        }

        $this->withLocation($group);
        $this->withStatus($group);

        if ($scope !== null) {
            $this->withScope($group, (array) $this->scoped($scope)
                ->where('fingerprint', $fingerprint)
                ->selectRaw('count(*) as count, min(recorded_at) as first_seen_at, max(recorded_at) as last_seen_at')
                ->first(), $scope);
        }

        return $this->withIntervalAndOngoing($group);
    }

    /**
     * Unresolved groups among `$fingerprints`, and up to `$limit` others last seen since `$since` that are new (first
     * seen since then) or reopened since then (resolved, then seen again), last seen first. `resolved_at` is kept: set, the
     * group was reopened.
     *
     * @param  list<string>  $fingerprints
     * @return list<object>
     */
    public function unresolved(CarbonInterface $since, array $fingerprints = [], int $limit = 100): array
    {
        $groups = ExceptionsModule::GROUPS;
        $from = Spyglass::stamp($since);

        return array_map($this->withLocation(...), Candidates::of(
            fn (?array $keys) => $this->whereUnresolved($this->groupsTable())->when(
                $keys !== null,
                fn (Builder $query) => $query->whereIn("{$groups}.fingerprint", $keys),
                fn (Builder $query) => $query->where("{$groups}.last_seen_at", '>=', $from)
                    ->where(fn (Builder $query) => $query->where("{$groups}.first_seen_at", '>=', $from)->orWhere(fn (Builder $query) => $query
                        ->whereNotNull("{$groups}.resolved_at")
                        // Reopened in the window: no occurrence stored between the resolution and the window. Occurrences
                        // are throttled, so the first one after the resolution may be missing, never one before the window.
                        ->whereNotExists(fn (Builder $query) => $query->from(ExceptionsModule::OCCURRENCES)
                            ->where('kind', 'exceptions')
                            ->whereColumn(ExceptionsModule::OCCURRENCES.'.fingerprint', "{$groups}.fingerprint")
                            ->whereColumn(ExceptionsModule::OCCURRENCES.'.recorded_at', '>', "{$groups}.resolved_at")
                            ->where(ExceptionsModule::OCCURRENCES.'.recorded_at', '<', $from)))),
            ),
            $fingerprints,
            'fingerprint',
            "{$groups}.last_seen_at",
            $this->clamp($limit),
        ));
    }

    public function countUnresolved(): int
    {
        return $this->whereUnresolved($this->groupsTable())->count();
    }

    /**
     * Where the group came from, most frequent first, with exact counts: occurrences are throttled.
     *
     * @return array<int, stdClass>
     */
    public function sources(string $fingerprint, int $limit = 100): array
    {
        return app(Sources::class)->of('exceptions', $fingerprint, $limit);
    }

    /**
     * Stored occurrences of a group, newest first. `trace` is a JSON list of `{file, line, function}`, `cause_class` and
     * `cause_message` those of the cause, if any.
     *
     * @return Paginator<int, object>
     */
    public function occurrences(string $fingerprint, int $perPage = 25, int $page = 1, ?string $scope = null): Paginator
    {
        $occurrences = $this->spyglass->connection()->table(ExceptionsModule::OCCURRENCES)
            ->select([
                'id', 'fingerprint', 'recorded_at as occurred_at', 'message', 'body',
                'source_type', 'source', 'source_id', 'ref', 'route', 'user_id', 'scope', 'context',
            ])
            ->where('kind', 'exceptions')
            ->where('fingerprint', $fingerprint)
            ->when($scope !== null, fn (Builder $query) => $query->where('scope', $scope))
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->simplePaginate($this->clamp($perPage), page: $page);

        foreach ($occurrences->items() as $occurrence) {
            $body = json_decode((string) data_get($occurrence, 'body'), true);
            $cause = is_array($body['cause'] ?? null) ? $body['cause'] : [];
            unset($occurrence->body);

            data_set($occurrence, 'trace', json_encode($body['trace'] ?? [], JSON_UNESCAPED_SLASHES));
            data_set($occurrence, 'cause_class', $cause['class'] ?? null);
            data_set($occurrence, 'cause_message', $cause['message'] ?? null);
        }

        return $occurrences;
    }

    /**
     * How many of the last 60 clock minutes, the current one included, have a stored occurrence of each group: a
     * lower bound, as the throttle window starts at the stored occurrence, not at the minute. One query.
     * Fingerprints are lowercase SHA-1: matched in any case, as MySQL does.
     *
     * @param  list<string>  $fingerprints
     * @return array<string, int> by fingerprint as given, 0 when not seen
     */
    public function activeMinutes(array $fingerprints, ?string $scope = null): array
    {
        if ($fingerprints === []) {
            return [];
        }

        $minute = Buckets::truncate('recorded_at', 'minute');
        $now = Date::now('UTC')->startOfMinute();

        // Bounds without milliseconds: on SQLite, `11:01:00` sorts before `11:01:00.000`.
        $minutes = $this->spyglass->connection()->table(ExceptionsModule::OCCURRENCES)
            ->select('fingerprint')
            ->selectRaw("count(distinct {$minute}) as minutes")
            ->where('kind', 'exceptions')
            ->whereIn('fingerprint', array_map(strtolower(...), $fingerprints))
            ->when($scope !== null, fn (Builder $query) => $query->where('scope', $scope))
            ->where('recorded_at', '>=', $now->copy()->subMinutes(59)->format('Y-m-d H:i:s'))
            ->where('recorded_at', '<', $now->copy()->addMinute()->format('Y-m-d H:i:s'))
            ->groupBy('fingerprint')
            ->pluck('minutes', 'fingerprint')
            ->mapWithKeys(fn ($count, $fingerprint) => [strtolower((string) $fingerprint) => (int) $count]);

        return array_combine($fingerprints, array_map(fn (string $fingerprint) => $minutes[strtolower($fingerprint)] ?? 0, $fingerprints));
    }

    /**
     * An occurrence newer than the resolution reopens the group.
     */
    public function resolve(string $fingerprint): bool
    {
        return $this->whereUnresolved($this->groupsTable()->where('fingerprint', $fingerprint))
            ->update(['resolved_at' => Spyglass::stamp(Date::now())]) > 0;
    }

    public function unresolve(string $fingerprint): bool
    {
        return $this->whereResolved($this->groupsTable()->where('fingerprint', $fingerprint))
            ->update(['resolved_at' => null]) > 0;
    }

    /**
     * Recorded occurrences per hour since `$from`, as `Buckets::entries()`. Throttled: at most one a minute per
     * exception and scope.
     *
     * @param  array{class?: string, scope?: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function hourly(CarbonInterface $from, array $filters = []): array
    {
        return Buckets::entries('exceptions', $from, fn (Builder $query) => $query
            ->when(isset($filters['scope']), fn (Builder $query) => $query->where('scope', $filters['scope'] ?? null))
            ->when(isset($filters['class']), fn (Builder $query) => $query->whereIn('fingerprint', fn (Builder $groups) => $groups
                ->from(ExceptionsModule::GROUPS)
                ->select('fingerprint')
                ->where('kind', 'exceptions')
                ->where('source_type', '')
                ->where('tag', $filters['class'] ?? null))));
    }

    /**
     * Exception classes of the groups, for filter suggestions.
     *
     * @return list<string>
     */
    public function classes(int $limit = 100): array
    {
        return array_values($this->spyglass->connection()->table(ExceptionsModule::GROUPS)
            ->where('kind', 'exceptions')
            ->where('source_type', '')
            ->whereNotNull('tag')
            ->distinct()
            ->orderBy('tag')
            ->limit($this->clamp($limit))
            ->pluck('tag')
            ->map(fn ($class) => (string) $class)
            ->all());
    }

    /**
     * Scopes of the occurrences, for filter suggestions.
     *
     * @return list<string>
     */
    public function scopes(int $limit = 100): array
    {
        return array_values($this->spyglass->connection()->table(ExceptionsModule::OCCURRENCES)
            ->where('kind', 'exceptions')
            ->whereNotNull('scope')
            ->distinct()
            ->orderBy('scope')
            ->limit($this->clamp($limit))
            ->pluck('scope')
            ->map(fn ($scope) => (string) $scope)
            ->all());
    }

    /**
     * The total row of each group: the others count its sources. Qualified, as `groups()` joins the occurrences.
     */
    /**
     * The exception group of the occurrence stored with `$ref`, with its `fingerprint` and `class`.
     */
    public function groupByRef(string $ref): ?object
    {
        $fingerprint = $this->spyglass->connection()->table(ExceptionsModule::OCCURRENCES)->where('ref', $ref)->where('kind', 'exceptions')->value('fingerprint');

        return $fingerprint === null ? null : $this->groupsTable()->where(ExceptionsModule::GROUPS.'.fingerprint', $fingerprint)->first();
    }

    protected function groupsTable(): Builder
    {
        $columns = ['id', 'fingerprint', 'tag as class', 'message', 'data', 'count', 'first_seen_at', 'last_seen_at', 'resolved_at'];

        return $this->spyglass->connection()->table(ExceptionsModule::GROUPS)
            ->select(array_map(fn (string $column) => ExceptionsModule::GROUPS.'.'.$column, $columns))
            ->where(ExceptionsModule::GROUPS.'.kind', 'exceptions')
            ->where(ExceptionsModule::GROUPS.'.source_type', '');
    }

    protected function scoped(string $scope): Builder
    {
        return $this->spyglass->connection()->table(ExceptionsModule::OCCURRENCES)->where('kind', 'exceptions')->where('scope', $scope);
    }

    /**
     * Replaces the totals of the group with those of `$scope`, the message with its latest there. After `withStatus()`:
     * the status is the group's.
     *
     * @param  array<string, mixed>  $totals  count, first_seen_at, last_seen_at
     */
    protected function withScope(object $group, array $totals, string $scope): object
    {
        foreach (['scoped_count', 'scoped_first_seen_at', 'scoped_last_seen_at'] as $key) {
            unset($group->{$key});
        }

        foreach ($totals as $key => $value) {
            data_set($group, $key, $key === 'count' ? (int) $value : $value);
        }

        // ponytail: a query per group of the page, bounded by its size; one query with a window function if it shows.
        data_set($group, 'message', $this->scoped($scope)
            ->where('fingerprint', data_get($group, 'fingerprint'))
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->value('message'));

        return $group;
    }

    protected function whereUnresolved(Builder $query): Builder
    {
        $groups = ExceptionsModule::GROUPS;

        return $query->where(fn (Builder $query) => $query->whereNull("{$groups}.resolved_at")->orWhereColumn("{$groups}.last_seen_at", '>', "{$groups}.resolved_at"));
    }

    protected function whereResolved(Builder $query): Builder
    {
        $groups = ExceptionsModule::GROUPS;

        return $query->whereNotNull("{$groups}.resolved_at")->whereColumn("{$groups}.last_seen_at", '<=', "{$groups}.resolved_at");
    }

    /**
     * `file` and `line` of the group's location, from its `data`.
     */
    protected function withLocation(object $group): object
    {
        $data = json_decode((string) data_get($group, 'data'), true);
        unset($group->data);

        data_set($group, 'file', is_array($data) ? $data['file'] ?? null : null);
        data_set($group, 'line', is_array($data) ? $data['line'] ?? null : null);

        return $group;
    }

    protected function withStatus(object $group): object
    {
        $resolvedAt = data_get($group, 'resolved_at');

        if ($resolvedAt !== null && data_get($group, 'last_seen_at') > $resolvedAt) {
            data_set($group, 'resolved_at', null);
        }

        return $group;
    }

    /**
     * `interval`: average seconds between occurrences, to the millisecond, null below two. `ongoing`: unresolved and
     * last seen within twice the interval, at least `MIN_ONGOING_SECONDS`. After `withStatus()` and `withScope()`.
     */
    protected function withIntervalAndOngoing(object $group): object
    {
        $count = (int) data_get($group, 'count');
        $first = data_get($group, 'first_seen_at');
        $last = data_get($group, 'last_seen_at');
        $interval = $count < 2 || $first === null || $last === null ? null
            : Date::parse((string) $first, 'UTC')->diffInSeconds(Date::parse((string) $last, 'UTC')) / ($count - 1);

        data_set($group, 'interval', $interval === null ? null : round($interval, 3));
        data_set($group, 'ongoing', $last !== null && data_get($group, 'resolved_at') === null
            && Date::parse((string) $last, 'UTC')->diffInSeconds(Date::now()) <= max(self::MIN_ONGOING_SECONDS, 2 * ($interval ?? 0)));

        return $group;
    }

    /**
     * @return positive-int
     */
    protected function clamp(int $perPage): int
    {
        return max(1, min($perPage, 100));
    }
}
