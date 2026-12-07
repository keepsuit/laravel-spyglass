<?php

namespace Keepsuit\Spyglass\Alerts;

use Carbon\CarbonInterface;
use Closure;
use InvalidArgumentException;

/**
 * An alert condition a module declares in `Module::alerts()`, evaluated by `spyglass:monitor` on every run while the
 * module is enabled and its `alerts.{name}` option, defaulting to `$enabledByDefault`, is on.
 *
 * `$evaluate` gets the keys failing so far, the start of the last hour and the most new failing keys it should
 * report, and returns each key it read as an `Alert` (failing) or `false` (ok). A key it leaves out is unknown and
 * keeps its state.
 *
 * @experimental
 */
final readonly class Condition
{
    /**
     * @param  Closure(list<string> $failing, CarbonInterface $since, int $limit): array<string, Alert|false>  $evaluate
     * @param  bool  $confirm  alert only for a key failing on two runs in a row
     */
    public function __construct(
        public string $name,
        public Closure $evaluate,
        public bool $enabledByDefault = true,
        public bool $confirm = false,
    ) {
        // Part of a config key and of the stored `{module}.{name}`.
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}\z/', $name) !== 1) {
            throw new InvalidArgumentException("Spyglass alert condition [{$name}] must be up to 32 lowercase letters, digits, `-` and `_`, starting with a letter.");
        }
    }
}
