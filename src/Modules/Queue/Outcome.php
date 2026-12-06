<?php

namespace Keepsuit\Spyglass\Modules\Queue;

/**
 * @internal
 */
enum Outcome: string
{
    case Done = 'done';

    /** No longer in the failer: already retried or removed. */
    case Missing = 'missing';

    case Failed = 'failed';

    public function message(): ?string
    {
        return match ($this) {
            self::Done => null,
            self::Missing => 'Already retried or removed.',
            self::Failed => 'The command failed.',
        };
    }
}
