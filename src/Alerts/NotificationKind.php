<?php

namespace Keepsuit\Spyglass\Alerts;

/**
 * @internal
 */
enum NotificationKind: string
{
    case Failing = 'failing';

    case Reminder = 'reminder';

    /** Only on a live channel, on the message already sent. */
    case Resolved = 'resolved';
}
