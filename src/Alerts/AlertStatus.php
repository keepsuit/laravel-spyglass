<?php

namespace Keepsuit\Spyglass\Alerts;

/**
 * The stored state of a key of an alert condition.
 *
 * @internal
 */
enum AlertStatus: string
{
    /** Failing for less than its grace period: nothing sent yet. */
    case Pending = 'pending';

    /** Open, also while it settles: `ok_since` in its alert marks it reading ok. */
    case Failing = 'failing';

    /** Recovered, kept until the next digest reports it. */
    case Closed = 'closed';

    /** Recovered, for a condition counting events: kept with its `notified` until its cooldown expires. */
    case Cooldown = 'cooldown';
}
