<?php

namespace Keepsuit\Spyglass\Metrics;

use InvalidArgumentException;

/**
 * A gauge a module declares in `Module::metrics()`, exposed by the metrics endpoint as `spyglass_{name}`. Its samples
 * are read on every scrape.
 *
 * @experimental
 */
final readonly class Family
{
    /**
     * @param  string  $name  without the `spyglass_` prefix, added by Spyglass
     * @param  list<array{array<string, string>, int|float}>  $samples  labels and value
     */
    public function __construct(
        public string $name,
        public string $help,
        public array $samples = [],
    ) {
        // An invalid name or label name makes Prometheus reject the whole scrape.
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\z/', $name) !== 1 || str_starts_with($name, 'spyglass_')) {
            throw new InvalidArgumentException("Spyglass metric [{$name}] must be letters, digits and `_`, not starting with a digit, without the `spyglass_` prefix.");
        }

        foreach ($samples as [$labels, $value]) {
            // A module is untyped at runtime: a null from `max()` on an empty table would render an empty value.
            // @phpstan-ignore booleanAnd.alwaysFalse, function.alreadyNarrowedType
            if (! is_int($value) && ! is_float($value)) {
                throw new InvalidArgumentException("Spyglass metric [{$name}] has a value that is not an int or a float.");
            }

            foreach (array_keys($labels) as $label) {
                if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\z/', (string) $label) !== 1 || str_starts_with((string) $label, '__')) {
                    throw new InvalidArgumentException("Spyglass metric [{$name}] cannot have a label named [{$label}]: use letters, digits and `_`, not starting with a digit or `__`.");
                }
            }
        }
    }
}
