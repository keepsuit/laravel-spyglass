<?php

namespace Keepsuit\Spyglass\Alerts;

enum NotificationKind: string
{
    case Failing = 'failing';

    case Reminder = 'reminder';

    case Resolved = 'resolved';
}
