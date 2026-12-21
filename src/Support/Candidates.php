<?php

namespace Keepsuit\Spyglass\Support;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\Alert;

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
     * behind them.
     *
     * @param  Closure(?list<string> $keys): Builder  $query  filtered on `$keys`, or narrowed to the others when null
     * @param  list<string>  $keys
     * @param  string  $property  of the key, in the rows
     * @return list<object>
     */
    public static function of(Closure $query, array $keys, string $property, string $latest, int $limit): array
    {
        $known = array_flip($keys);
        $others = $query(null)->orderByDesc($latest)->limit($limit + count($keys))->get();

        $rows = $others->reject(fn (object $row) => isset($known[(string) data_get($row, $property)]))->take($limit)->values()->all();

        // Chunked: SQLite binds at most 999 parameters in older builds.
        foreach (array_chunk($keys, 500) as $chunk) {
            array_push($rows, ...$query($chunk)->get()->all());
        }

        return array_values($rows);
    }

    /**
     * The rows that fail: those of `$failing`, which keep failing until their condition reads them ok, and the others
     * with their `recent` failures at their threshold. `$thresholds` is one threshold for every key, or maps a key pattern,
     * where `*` matches any part, to its threshold: the first matching pattern other than `*` wins, then `*`, then
     * `$default`.
     *
     * @template TRow of object
     *
     * @param  list<TRow>  $rows
     * @param  list<string>  $failing
     * @return list<TRow>
     */
    public static function atThreshold(array $rows, array $failing, string $property, mixed $thresholds, int $default = 3): array
    {
        $thresholds = is_numeric($thresholds) ? ['*' => $thresholds] : (is_array($thresholds) ? $thresholds : []);
        $failing = array_flip($failing);

        return array_values(array_filter($rows, function (object $row) use ($property, $thresholds, $failing, $default) {
            $key = (string) data_get($row, $property);
            $threshold = $thresholds['*'] ?? $default;

            foreach ($thresholds as $pattern => $value) {
                if ($pattern !== '*' && Str::is((string) $pattern, $key)) {
                    $threshold = $value;

                    break;
                }
            }

            return isset($failing[$key]) || (int) data_get($row, 'recent') >= max(1, (int) $threshold);
        }));
    }
}
