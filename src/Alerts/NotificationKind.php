<?php

namespace Keepsuit\Spyglass\Alerts;

/**
 * @internal
 */
enum NotificationKind: string
{
    case Failing = 'failing';

    case Reminder = 'reminder';

    case Resolved = 'resolved';
}
