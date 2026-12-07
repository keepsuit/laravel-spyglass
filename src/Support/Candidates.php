<?php

namespace Keepsuit\Spyglass\Support;

use Closure;
use Illuminate\Database\Query\Builder;
use Keepsuit\Spyglass\Alerts\Alert;

/**
 * The rows an alert condition reads: its failing keys, and the candidates to start failing.
 *
 * @internal
 */
final class Candidates
{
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
     * Each of `$keys` ok, unless one of `$rows` reads it failing.
     *
     * @param  list<string>  $keys
     * @param  iterable<object>  $rows
     * @param  string  $property  of the key, in the rows
     * @param  Closure(object $row, string $key): Alert  $alert
     * @return array<string, Alert|false>
     */
    public static function alerts(array $keys, iterable $rows, string $property, Closure $alert): array
    {
        $results = array_fill_keys($keys, false);

        foreach ($rows as $row) {
            $key = (string) data_get($row, $property);
            $results[$key] = $alert($row, $key);
        }

        return $results;
    }
}
