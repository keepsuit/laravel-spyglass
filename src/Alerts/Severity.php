<?php

namespace Keepsuit\Spyglass\Alerts;

/**
 * Where an alert goes: the channels right away, or only the daily digest.
 *
 * @experimental
 */
enum Severity: string
{
    case Immediate = 'immediate';

    case Digest = 'digest';
}
