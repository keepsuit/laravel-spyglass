<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Keepsuit\Spyglass\Spyglass;

/**
 * The health checks shared by the monitoring endpoints of one host for a few seconds: each run can take seconds.
 *
 * @phpstan-import-type CheckResult from HealthQueries
 *
 * @internal
 */
class SharedChecks
{
    protected const int SHARED_FOR = 5;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * @return list<CheckResult>
     */
    public function checks(): array
    {
        // Per host: they check the connections of the process, so a healthy pod must not answer for a failing one.
        $host = $this->host();

        if ($host === null || $host === '') {
            return app(HealthQueries::class)->checks();
        }

        return $this->spyglass->remember('spyglass:monitoring:health-checks:'.sha1($host), self::SHARED_FOR, fn () => app(HealthQueries::class)->checks());
    }

    protected function host(): ?string
    {
        return gethostname() ?: null;
    }
}
