<?php

namespace Keepsuit\Spyglass\Health;

use Closure;
use InvalidArgumentException;

/**
 * A health check a module declares in `Module::healthChecks()`, keyed `{module}:{key}`. `$unit` follows a numeric value
 * on the Health page, such as `ms`.
 *
 * @experimental
 */
final readonly class Check
{
    /**
     * @param  string  $key  unique in the module
     * @param  Closure(): Result  $check
     */
    public function __construct(
        public string $key,
        public string $label,
        public Closure $check,
        public ?string $unit = null,
    ) {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Spyglass health check keys cannot be blank.');
        }
    }
}
