<?php

namespace Keepsuit\Spyglass\Alerts;

use Carbon\CarbonInterface;
use Closure;
use InvalidArgumentException;

/**
 * An alert condition a module declares in `Module::alerts()`, evaluated by `spyglass:monitor` on every run while the
 * module is enabled and its `alerts.{name}` option, defaulting to `$enabledByDefault`, is on. `alerts` set to `false`
 * turns off every condition of the module. The option can also be an array, which turns it on unless its `enabled`
 * is false, and overrides `severity`, `grace` and `cooldown`.
 *
 * `$evaluate` gets the keys failing so far, the start of the last hour and the most keys it should start failing,
 * and returns each key it read as an `Alert` (failing) or `false` (ok). A key it leaves out or reports as null is
 * unknown and keeps its state. Past the limit, the other new failing keys wait for the next runs.
 *
 * @experimental
 */
final readonly class Condition
{
    public ?int $cooldown;

    /**
     * @param  Closure(list<string> $failing, CarbonInterface $since, int $limit): array<string, Alert|false|null>  $evaluate
     * @param  int  $grace  minutes a key must stay failing before it alerts
     * @param  bool  $recovery  whether a recovered key is reported in the digest: false for a condition counting events
     * @param  (Closure(CarbonInterface $since): list<string>)|null  $counts  the digest lines of what happened since `$since`, grouped with counts
     * @param  ?int  $cooldown  minutes after a notification before the same key is sent again, ignored with `$recovery`:
     *                          a condition with a state has none
     */
    public function __construct(
        public string $name,
        public Closure $evaluate,
        public bool $enabledByDefault = true,
        public int $grace = 0,
        public Severity $severity = Severity::Immediate,
        public bool $recovery = true,
        public ?Closure $counts = null,
        ?int $cooldown = null,
    ) {
        $this->cooldown = $recovery ? null : $cooldown;

        // Part of a config key and of the stored `{module}.{name}`.
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}\z/', $name) !== 1) {
            throw new InvalidArgumentException("Spyglass alert condition [{$name}] must be up to 32 lowercase letters, digits, `-` and `_`, starting with a letter.");
        }
    }

    /**
     * With the `severity`, `grace` and `cooldown` of its module option.
     *
     * @param  array<string, mixed>  $options
     */
    public function configured(array $options): self
    {
        $severity = isset($options['severity']) ? Severity::tryFrom((string) $options['severity']) : null;
        $grace = $options['grace'] ?? null;
        $cooldown = $options['cooldown'] ?? null;

        return new self(
            $this->name,
            $this->evaluate,
            $this->enabledByDefault,
            is_numeric($grace) ? max(0, (int) $grace) : $this->grace,
            $severity ?? $this->severity,
            $this->recovery,
            $this->counts,
            is_numeric($cooldown) ? max(0, (int) $cooldown) : $this->cooldown,
        );
    }
}
