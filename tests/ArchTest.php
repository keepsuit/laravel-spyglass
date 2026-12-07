<?php

arch('it will not use debugging functions')
    ->expect(['dd', 'dump', 'ray'])
    ->each->not->toBeUsed();

arch('modules do not depend on the agent reports')
    ->expect('Keepsuit\Spyglass\Modules')
    ->not->toUse('Keepsuit\Spyglass\Agent\Reports');
