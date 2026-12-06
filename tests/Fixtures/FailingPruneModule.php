<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Keepsuit\Spyglass\Modules\Module;
use RuntimeException;

class FailingPruneModule extends Module
{
    public static function name(): string
    {
        return 'failing';
    }

    public function prune(): array
    {
        throw new RuntimeException('Prune failed');
    }
}
