<?php

namespace Keepsuit\Spyglass\Alerts;

/**
 * @internal
 */
enum AlertStatus: string
{
    /** Failing for less than its grace period: nothing sent yet. */
    case Pending = 'pending';

    /** Open, also while it settles: `ok_since` in its alert marks it reading ok. */
    case Failing = 'failing';

    /** Not failing, kept until the digest reports its recoveries and its cooldown expires. */
    case Closed = 'closed';
}
