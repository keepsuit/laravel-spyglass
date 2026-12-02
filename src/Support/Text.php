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
}
