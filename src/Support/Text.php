<?php

namespace Keepsuit\Spyglass\Support;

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
}
