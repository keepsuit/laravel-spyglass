<?php

namespace Keepsuit\Spyglass\Alerts;

use Carbon\CarbonInterface;
use Closure;
use InvalidArgumentException;

/**
 * An alert condition a module declares in `Module::alerts()`, turned on or off by its `alerts.{name}` option.
 * `$evaluate` gets the keys failing so far, the start of the last hour and the most keys it should start failing, and
 * returns each key it read as an `Alert` (failing) or `false` (ok). A key left out or null is unknown and keeps its
 * state.
 *
 * @experimental
 *
 * @phpstan-import-type Recovery from AlertRow
 * @phpstan-import-type DigestRow from DigestNotification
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
        /**
         * In place of one digest row per alert with a `$group`, after every other row.
         *
         * @internal
         *
         * @var (Closure(list<array{group: array<string, mixed>, since: ?string, muted: bool}> $open, list<non-empty-list<Recovery>> $resolved): array{list<DigestRow>, list<DigestRow>})|null
         */
        public ?Closure $digestRows = null,
    ) {
        $this->cooldown = $recovery ? null : $cooldown;

        // Part of a config key and of the stored `{module}.{name}`.
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}\z/', $name) !== 1) {
            throw new InvalidArgumentException("Spyglass alert condition [{$name}] must be up to 32 lowercase letters, digits, `-` and `_`, starting with a letter.");
        }
    }

    /**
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
            $this->digestRows,
        );
    }
}
