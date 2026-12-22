<?php

namespace Keepsuit\Spyglass\Support;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * The rows an alert condition reads: its failing keys, and the candidates to start failing.
 *
 * @internal
 */
final class Candidates
{
    /** Minutes a candidate's failures count over against its threshold. */
    public const int RECENT = 15;

    /**
     * The rows of `$keys`, and up to `$limit` others, latest first. The others skip the keys, so a new one never waits
     * behind them, and are only those `$candidate` keeps, before the limit: a key at its threshold never waits behind
     * keys below theirs. With `$candidate`, `$query(null)` must narrow the others to a bounded set.
     *
     * @param  Closure(?list<string> $keys): Builder  $query  filtered on `$keys`, or narrowed to the others when null
     * @param  list<string>  $keys
     * @param  string  $property  of the key, in the rows
     * @param  (Closure(object): bool)|null  $candidate
     * @return list<object>
     */
    public static function of(Closure $query, array $keys, string $property, string $latest, int $limit, ?Closure $candidate = null): array
    {
        $known = array_flip($keys);
        $others = $query(null)->orderByDesc($latest)->when($candidate === null, fn (Builder $query) => $query->limit($limit + count($keys)))->get();

        $rows = $others->reject(fn (object $row) => isset($known[(string) data_get($row, $property)]))
            ->when($candidate !== null, fn ($rows) => $rows->filter($candidate))
            ->take($limit)->values()->all();

        // Chunked: SQLite binds at most 999 parameters in older builds.
        foreach (array_chunk($keys, 500) as $chunk) {
            array_push($rows, ...$query($chunk)->get()->all());
        }

        return array_values($rows);
    }

    /**
     * The threshold of a key: `$thresholds` is one threshold for every key, or maps a key pattern, where `*` matches any
     * part, to its threshold. The first matching pattern other than `*` wins, then `*`, then `$default`; at least 1.
     *
     * @return Closure(string $key): int
     */
    public static function threshold(mixed $thresholds, int $default): Closure
    {
        $thresholds = is_numeric($thresholds) ? ['*' => $thresholds] : (is_array($thresholds) ? $thresholds : []);

        return function (string $key) use ($thresholds, $default): int {
            foreach ($thresholds as $pattern => $value) {
                if ($pattern !== '*' && Str::is((string) $pattern, $key)) {
                    return max(1, (int) $value);
                }
            }

            return max(1, (int) ($thresholds['*'] ?? $default));
        };
    }
}
