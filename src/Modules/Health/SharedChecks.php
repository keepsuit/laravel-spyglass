<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Keepsuit\Spyglass\Spyglass;
use Throwable;

/**
 * The health checks shared by the monitoring endpoints of one host for a few seconds: each run can take seconds.
 *
 * @phpstan-import-type Check from HealthQueries
 *
 * @internal
 */
class SharedChecks
{
    protected const int SHARED_FOR = 5;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * The health checks, once per key, run live when the cache is down or the host is unknown.
     *
     * @return list<Check>
     */
    public function checks(): array
    {
        // Per host: they check the connections of the process, so a healthy pod must not answer for a failing one.
        $host = $this->host();

        if ($host === null || $host === '') {
            return app(HealthQueries::class)->checks();
        }

        $key = 'spyglass:monitoring:health-checks:'.sha1($host);

        try {
            $checks = $this->spyglass->cache()->get($key);
        } catch (Throwable) {
            $checks = null;
        }

        if (! is_array($checks)) {
            $checks = app(HealthQueries::class)->checks();

            try {
                $this->spyglass->cache()->put($key, $checks, self::SHARED_FOR);
            } catch (Throwable) {
            }
        }

        /** @var list<Check> $checks */
        return $checks;
    }

    protected function host(): ?string
    {
        return gethostname() ?: null;
    }
}
