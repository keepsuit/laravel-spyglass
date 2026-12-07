<?php

namespace Keepsuit\Spyglass\Alerts;

/**
 * The stored state of a key of an alert condition.
 *
 * @internal
 */
enum AlertStatus: string
{
    /** Failing, until the next run confirms it. */
    case Pending = 'pending';

    case Failing = 'failing';

    /** Recovered, with a recovery still owed to a channel. */
    case Resolved = 'resolved';
}
