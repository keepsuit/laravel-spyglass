<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Modules\Exceptions\ExceptionQueries;
use Keepsuit\Spyglass\Modules\Health\HealthQueries;
use Keepsuit\Spyglass\Modules\Queue\QueueQueries;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Throwable;

/**
 * The endpoints for external monitoring: a health check for uptime monitors and Prometheus metrics.
 *
 * @internal
 */
class MonitoringController
{
    public function __construct(protected Spyglass $spyglass) {}

    /** Set by a proxy: a scrape from inside the cluster reaches the service directly, internet traffic never does. */
    protected const array PROXY_HEADERS = ['X-Forwarded-For', 'Forwarded', 'X-Real-IP'];

    public function metrics(Request $request): Response
    {
        // The raw headers, not `ip()`: trusted proxies would replace the address with the client's.
        abort_if(config('spyglass.metrics.internal_only') && collect(self::PROXY_HEADERS)->contains(fn (string $header) => $request->headers->has($header)), 403);
        $this->authenticate(config('spyglass.metrics.token'), $request->bearerToken());

        return response($this->spyglass->ignore($this->render(...)), 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
    }

    /**
     * 200 when everything is fine, 503 with the failing checks: only their key and status, as it is reachable from the
     * internet.
     */
    public function health(Request $request): JsonResponse
    {
        $token = $request->bearerToken() ?? $request->query('token');
        $this->authenticate(config('spyglass.health.token'), is_string($token) ? $token : null);

        $failing = [];

        try {
            $age = app(Heartbeats::class)->schedulerAge();
            $late = config('spyglass.health.scheduler_late_after');

            if ($age === null || $age > (is_numeric($late) ? (int) $late : 300)) {
                $failing[] = ['key' => 'scheduler', 'status' => $age === null ? 'unknown' : 'late'];
            }
        } catch (Throwable $e) {
            $this->spyglass->report('Spyglass could not read the scheduler heartbeat', $e);
            $failing[] = ['key' => 'scheduler', 'status' => 'unavailable'];
        }

        if ($this->spyglass->enabled('health')) {
            try {
                foreach (app(HealthQueries::class)->checks() as $check) {
                    if ($check['status'] === 'error') {
                        $failing[] = ['key' => $check['key'], 'status' => 'error'];
                    }
                }
            } catch (Throwable $e) {
                // Not a 500: with debug mode on, its page would show the exception on a public URL.
                $this->spyglass->report('Spyglass could not run the health checks', $e);
                $failing[] = ['key' => 'health', 'status' => 'unavailable'];
            }
        }

        return response()->json(['status' => $failing === [] ? 'ok' : 'failing', 'failing' => $failing], $failing === [] ? 200 : 503);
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
                );
            }],
            'failed jobs' => ['queue', fn () => $this->family('spyglass_queue_failed_jobs', 'Failed jobs kept until retried, forgotten or pruned.', [[[], app(QueueQueries::class)->failedJobs(perPage: 1)->total()]])],
            'exceptions' => ['exceptions', fn () => $this->family('spyglass_exception_groups_unresolved', 'Unresolved exception groups.', [[[], app(ExceptionQueries::class)->countUnresolved()]])],
            'schedule' => ['schedule', fn () => $this->family('spyglass_schedule_failing_tasks', 'Scheduled tasks whose last run failed or was interrupted, or with a missed run.', [[[], app(Reports::class)->schedule(failed: true)['total']]])],
            'health' => ['health', fn () => $this->family(
                'spyglass_health_check_status',
                'Status of each health check, 1 for the current one. Checks that only inform, such as versions, are left out.',
                array_merge(...array_map(
                    fn (array $check) => array_map(fn (string $status) => [['check' => $check['key'], 'status' => $status], $check['status'] === $status ? 1 : 0], ['ok', 'warning', 'error']),
                    array_values(array_filter(app(HealthQueries::class)->checks(), fn (array $check) => $check['status'] !== 'info')),
                )),
            )],
        ];

        $body = '';

        foreach ($metrics as $name => [$module, $metric]) {
            if ($module === null || $this->spyglass->enabled($module)) {
                try {
                    $body .= $metric();
                } catch (Throwable $e) {
                    $this->spyglass->report("Spyglass could not read the {$name} metrics", $e);
                }
            }
        }

        return $body;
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
            $pairs = array_map(fn (string $label, string $text) => $label.'="'.str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $text).'"', array_keys($labels), $labels);
            $text .= $name.($pairs === [] ? '' : '{'.implode(',', $pairs).'}')." {$value}\n";
        }

        return $text;
    }

    /**
     * 404 without a configured token: cached routes outlive its removal.
     */
    protected function authenticate(mixed $expected, ?string $given): void
    {
        abort_unless(is_string($expected) && $expected !== '', 404);
        abort_unless($given !== null && hash_equals($expected, $given), 401);
    }
}
