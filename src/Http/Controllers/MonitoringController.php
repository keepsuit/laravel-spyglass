<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The endpoints for external monitoring: a health check for uptime monitors and Prometheus metrics.
 *
 * @phpstan-import-type Check from HealthQueries
 *
 * @internal
 */
class MonitoringController
{
    /** Set by a proxy: a scrape from inside the cluster reaches the service directly, internet traffic never does. */
    protected const array PROXY_HEADERS = ['X-Forwarded-For', 'Forwarded', 'X-Real-IP'];

    /** Seconds the health checks are shared between requests: each run can take seconds. */
    protected const int CHECKS_FOR = 5;

    public function __construct(protected Spyglass $spyglass) {}

    /**
     * The token of the endpoint, null when it is off: anything but a non-blank string.
     */
    public static function token(string $endpoint): ?string
    {
        $token = config("spyglass.{$endpoint}.token");

        return is_string($token) && trim($token) !== '' ? $token : null;
    }

    public function metrics(Request $request): Response
    {
        // The raw headers, not `ip()`: trusted proxies would replace the address with the client's. Defaults to on when
        // a published config predates the option: it is merged only at the top level.
        $proxied = config('spyglass.metrics.internal_only', true) && collect(self::PROXY_HEADERS)->contains(fn (string $header) => $request->headers->has($header));

        return $this->denial('metrics', $request->bearerToken(), $proxied)
            ?? response($this->spyglass->ignore($this->render(...)), 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
    }

    /**
     * 200 when everything is fine, 503 with the failing checks: only their key and status, as it is reachable from the
     * internet.
     */
    public function health(Request $request): Response
    {
        $token = $request->bearerToken() ?? $request->query('token');
        $denial = $this->denial('health', is_string($token) ? $token : null);

        if ($denial !== null) {
            return $denial;
        }

        $failing = [];
        $failures = [];

        try {
            $age = app(Heartbeats::class)->schedulerAge();
            $late = config('spyglass.health.scheduler_late_after');

            if ($age === null || $age > (is_numeric($late) ? (int) $late : 300)) {
                $failing[] = ['key' => 'scheduler', 'status' => $age === null ? 'unknown' : 'late'];
            }
        } catch (Throwable $e) {
            $failures['scheduler heartbeat'] = $e;
            $failing[] = ['key' => 'scheduler', 'status' => 'unavailable'];
        }

        // Nothing may reach the exception renderer: with debug mode on, its page would show a trace on a public URL.
        try {
            foreach ($this->spyglass->enabled('health') ? $this->checks() : [] as $check) {
                if ($check['status'] === 'error') {
                    $failing[] = ['key' => $check['key'], 'status' => 'error'];
                }
            }
        } catch (Throwable $e) {
            $failures['health checks'] = $e;
            $failing[] = ['key' => 'health', 'status' => 'unavailable'];
        }

        $this->report($failures, 'for the health endpoint');

        // A key names a connection or a queue as configured, which need not be UTF-8.
        return response()->json(['status' => $failing === [] ? 'ok' : 'failing', 'failing' => $failing], $failing === [] ? 200 : 503, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Plain answers, not `abort()`: with debug mode on, the exception rendering would show a trace to anyone.
     */
    protected function denial(string $endpoint, ?string $given, bool $proxied = false): ?Response
    {
        $token = self::token($endpoint);
        $plain = fn (int $status, string $text, array $headers = []) => response($text, $status, ['Content-Type' => 'text/plain; charset=utf-8', ...$headers]);

        return match (true) {
            // Cached routes outlive the removal of the token.
            $token === null => $plain(404, 'Not Found'),
            $proxied => $plain(403, 'Forbidden'),
            $given === null || ! hash_equals($token, $given) => $plain(401, 'Unauthorized', ['WWW-Authenticate' => 'Bearer']),
            default => null,
        };
    }

    /**
     * Every metric read live. A metric of a disabled module, or one that cannot be read, is left out: a gauge must not
     * read 0 when its value is unknown.
     */
    protected function render(): string
    {
        $metrics = [
            'scheduler' => [null, function () {
                $age = app(Heartbeats::class)->schedulerAge();

                return $this->family('spyglass_scheduler_heartbeat_age_seconds', 'Seconds since the last run of spyglass:monitor. Absent when it never ran.', $age === null ? [] : [[[], $age]]);
            }],
            'queue heartbeats' => ['queue', function () {
                $queues = app(QueueQueries::class)->heartbeats();
                $labels = fn (array $queue) => ['connection' => $queue['connection'], 'queue' => $queue['queue']];

                return $this->family(
                    'spyglass_queue_oldest_pending_job_age_seconds',
                    'Age in seconds of the oldest pending job of the queue, 0 without one. Absent when the driver cannot report it.',
                    array_values(array_map(fn (array $queue) => [$labels($queue), (int) $queue['oldest_pending_seconds']], array_filter($queues, fn (array $queue) => $queue['oldest_pending_seconds'] !== null))),
                ).$this->family(
                    'spyglass_queue_oldest_pending_job_age_available',
                    'Whether the driver reports the age of the oldest pending job of the queue.',
                    array_map(fn (array $queue) => [$labels($queue), $queue['oldest_pending_seconds'] === null ? 0 : 1], $queues),
                ).$this->family(
                    'spyglass_queue_stuck_after_seconds',
                    'Seconds the oldest pending job of the queue can wait before the queue is stuck.',
                    array_map(fn (array $queue) => [$labels($queue), $queue['stuck_after_seconds']], $queues),
                );
            }],
            'failed jobs' => ['queue', fn () => $this->family('spyglass_queue_failed_jobs', 'Failed jobs kept until retried, forgotten or pruned.', [[[], app(QueueQueries::class)->countFailedJobs()]])],
            'exceptions' => ['exceptions', fn () => $this->family('spyglass_exception_groups_unresolved', 'Unresolved exception groups.', [[[], app(ExceptionQueries::class)->countUnresolved()]])],
            'schedule' => ['schedule', fn () => $this->family('spyglass_schedule_failing_tasks', 'Scheduled tasks whose last run failed or was interrupted, or with a missed run.', [[[], app(Reports::class)->schedule(failed: true)['total']]])],
            'health' => ['health', $this->healthFamily(...)],
        ];

        $body = '';
        $failures = [];

        foreach ($metrics as $name => [$module, $metric]) {
            try {
                if ($module === null || $this->spyglass->enabled($module)) {
                    $body .= $metric();
                }
            } catch (Throwable $e) {
                $failures[$name] = $e;
            }
        }

        $this->report($failures, 'metrics');

        return $body;
    }

    protected function healthFamily(): string
    {
        $samples = [];

        foreach ($this->checks() as $check) {
            foreach (['ok', 'info', 'warning', 'error'] as $status) {
                $samples[] = [['check' => $check['key'], 'status' => $status], $check['status'] === $status ? 1 : 0];
            }
        }

        return $this->family('spyglass_health_check_status', 'Status of each health check, 1 for the current one.', $samples);
    }

    /**
     * The health checks, once per key, shared by the requests of this host within a few seconds. Run live when the cache
     * is down or the host is unknown.
     *
     * @return list<Check>
     */
    protected function checks(): array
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
                $this->spyglass->cache()->put($key, $checks, self::CHECKS_FOR);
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

    /**
     * A gauge in the Prometheus text exposition format.
     *
     * @param  list<array{array<string, string>, int}>  $samples  labels and value
     */
    protected function family(string $name, string $help, array $samples): string
    {
        $text = "# HELP {$name} {$help}\n# TYPE {$name} gauge\n";

        foreach ($samples as [$labels, $value]) {
            // Valid UTF-8: Prometheus rejects the whole scrape otherwise.
            $pairs = array_map(fn (string $label, string $labelValue) => $label.'="'.str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], mb_scrub($labelValue, 'UTF-8')).'"', array_keys($labels), $labels);
            $text .= $name.($pairs === [] ? '' : '{'.implode(',', $pairs).'}')." {$value}\n";
        }

        return $text;
    }

    /**
     * One report for the request: they are throttled to one a minute, so a second one would be lost.
     *
     * @param  array<string, Throwable>  $failures
     */
    protected function report(array $failures, string $what): void
    {
        if ($failures !== []) {
            $this->spyglass->report('Spyglass could not read the '.implode(', ', array_keys($failures))." {$what}", reset($failures));
        }
    }
}
