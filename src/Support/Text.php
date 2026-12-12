<?php

namespace Keepsuit\Spyglass\Support;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * @internal
 */
final class Text
{
    /**
     * Cut to fit a column of `$length` characters. Invalid UTF-8 and NUL bytes (anonymous class names have one)
     * would make PostgreSQL reject the whole batch.
     */
    public static function clip(string $value, int $length = 4096): string
    {
        return mb_substr(mb_scrub(str_replace("\0", '', $value), 'UTF-8'), 0, $length, 'UTF-8');
    }

    /**
     * A count of the items read, `100+` when more were left unread.
     */
    public static function count(int $count, bool $more): int|string
    {
        return $more ? "{$count}+" : $count;
    }

    /**
     * Seconds as `<1s`, `~45s`, `~2m`, `~24h` or `~3d`, in the largest unit it reaches, days from two so a daily
     * interval reads `~24h`. Rounding never crosses into the next unit's value: 3599s is `~60m`, 3600s `~1h`.
     */
    public static function interval(int|float $seconds): string
    {
        foreach (['d' => 172800, 'h' => 3600, 'm' => 60, 's' => 1] as $unit => $from) {
            if ($seconds >= $from) {
                return '~'.round($seconds / ($unit === 'd' ? 86400 : $from)).$unit;
            }
        }

        return '<1s';
    }

    /**
     * The first line, clipped: a message can embed a stack trace. Null when blank.
     */
    public static function firstLine(mixed $value, int $length = 200): ?string
    {
        // Valid UTF-8 first: the pattern fails on anything else.
        $line = trim((preg_split('/\R/u', mb_scrub((string) $value, 'UTF-8'), 2) ?: [''])[0]);

        return $line === '' ? null : (mb_strlen($line, 'UTF-8') > $length ? self::clip($line, $length).'…' : $line);
    }

    /**
     * The whole minutes from `$since` to now, as `60 minutes`.
     */
    public static function minutesSince(CarbonInterface $since): string
    {
        return (int) round($since->diffInMinutes(Date::now())).' minutes';
    }

    /**
     * A stored UTC datetime, to the second, as `Y-m-d H:i:s UTC`.
     */
    public static function datetime(mixed $value): string
    {
        return Date::parse((string) $value, 'UTC')->format('Y-m-d H:i:s').' UTC';
    }

    /**
     * ISO 8601 in UTC, to the second: drivers return stored datetimes with or without milliseconds.
     */
    public static function iso(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof DateTimeInterface => Date::instance($value)->utc()->toIso8601ZuluString(),
            default => Date::parse((string) $value, 'UTC')->toIso8601ZuluString(),
        };
    }

    /**
     * At most `$length` characters, `…` past them.
     */
    public static function excerpt(mixed $value, int $length = 1000): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = (string) $value;

        return mb_strlen($value) <= $length ? $value : mb_substr($value, 0, $length).'…';
    }

    /**
     * A query string with the value of every key outside `$allowlist` replaced by `***`: values can hold tokens and
     * personal data. `items[0]=a` is allowed by `items`.
     *
     * @param  array<array-key, mixed>  $allowlist
     */
    public static function maskQuery(string $query, array $allowlist): string
    {
        if ($query === '') {
            return '';
        }

        return collect(explode('&', $query))
            ->map(function (string $pair) use ($allowlist) {
                $key = Str::before($pair, '=');

                return in_array(Str::before(urldecode($key), '['), $allowlist, true) ? $pair : "{$key}=***";
            })
            ->implode('&');
    }
}
