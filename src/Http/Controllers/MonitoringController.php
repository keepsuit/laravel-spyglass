<?php

namespace Keepsuit\Spyglass\Http\Controllers;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\Health\SharedChecks;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Support\Heartbeats;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The endpoints for external monitoring: a health check for uptime monitors and Prometheus metrics.
 *
 * @internal
 */
class MonitoringController
{
    public function __construct(protected Spyglass $spyglass) {}

    /**
     * Whether the endpoint is on: enabled, and its token unset or a string. Any other token keeps it off, never open.
     */
    public static function enabled(string $endpoint): bool
    {
        $token = config("spyglass.monitoring.{$endpoint}.token");

        return (bool) config("spyglass.monitoring.{$endpoint}.enabled") && ($token === null || is_string($token));
    }

    /**
     * The token the endpoint requires, null when it is open.
     */
    protected static function token(string $endpoint): ?string
    {
        $token = config("spyglass.monitoring.{$endpoint}.token");

        return is_string($token) && trim($token) !== '' ? $token : null;
    }

    public function metrics(Request $request): Response
    {
        return $this->denial('metrics', $request->bearerToken())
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
            $late = config('spyglass.monitoring.health.scheduler_late_after');

            if ($age === null || $age > (is_numeric($late) ? (int) $late : 300)) {
                $failing[] = ['key' => 'scheduler', 'status' => $age === null ? 'unknown' : 'late'];
            }
        } catch (Throwable $e) {
            $failures['scheduler heartbeat'] = $e;
            $failing[] = ['key' => 'scheduler', 'status' => 'unavailable'];
        }

        // Nothing may reach the exception renderer: with debug mode on, its page would show a trace on a public URL.
        try {
            foreach ($this->spyglass->enabled('health') ? app(SharedChecks::class)->checks() : [] as $check) {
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
    protected function denial(string $endpoint, ?string $given): ?Response
    {
        $token = self::token($endpoint);
        $plain = fn (int $status, string $text, array $headers = []) => response($text, $status, ['Content-Type' => 'text/plain; charset=utf-8', ...$headers]);

        return match (true) {
            // Cached routes outlive the endpoint being turned off.
            ! self::enabled($endpoint) => $plain(404, 'Not Found'),
            $token !== null && ($given === null || ! hash_equals($token, $given)) => $plain(401, 'Unauthorized', ['WWW-Authenticate' => 'Bearer']),
            default => null,
        };
    }

    /**
     * Every metric family read live: the scheduler heartbeat, then those of the enabled modules. A module that cannot be
     * read is left out, as a gauge must not read 0 when its value is unknown, and so is a name already exposed.
     */
    protected function render(): string
    {
        // Labelled apart from the module names, which have no spaces: a module named `scheduler` is not the heartbeat.
        $sources = [];
        $failures = [];
        $exposed = [];

        try {
            $age = app(Heartbeats::class)->schedulerAge();
            $sources[] = ['scheduler heartbeat', [new Family('scheduler_heartbeat_age_seconds', 'Seconds since the last run of spyglass:monitor. Absent when it never ran.', $age === null ? [] : [[[], $age]])]];
        } catch (Throwable $e) {
            $failures['scheduler heartbeat'] = $e;
            // Its absence is the stopped-scheduler signal: no module value may take its place.
            $exposed['spyglass_scheduler_heartbeat_age_seconds'] = 'scheduler heartbeat';
        }

        try {
            foreach ($this->spyglass->moduleClasses() as $module => $class) {
                try {
                    $sources[] = [$module, app($class)->metrics()];
                } catch (Throwable $e) {
                    $failures[$module] = $e;
                }
            }
        } catch (Throwable $e) {
            $failures['module list'] = $e;
        }

        $body = '';

        foreach ($sources as [$source, $families]) {
            foreach ($families as $family) {
                // Reported as the module's until the family is known to be one.
                $key = $source;

                try {
                    if (! $family instanceof Family) {
                        throw new InvalidArgumentException("Spyglass metric families of [{$source}] must be instances of ".Family::class.'.');
                    }

                    $name = 'spyglass_'.$family->name;
                    $key = "{$source} {$name}";

                    if (isset($exposed[$name])) {
                        throw new InvalidArgumentException("Spyglass metric family [{$name}] of [{$source}] is already exposed by [{$exposed[$name]}].");
                    }

                    $body .= $this->family($family);
                    $exposed[$name] = $source;
                } catch (Throwable $e) {
                    $failures[$key] = $e;
                }
            }
        }

        $this->report($failures, 'metrics');

        return $body;
    }

    /**
     * A gauge in the Prometheus text exposition format.
     */
    protected function family(Family $family): string
    {
        $name = 'spyglass_'.$family->name;
        $help = str_replace(['\\', "\n"], ['\\\\', '\\n'], mb_scrub($family->help, 'UTF-8'));
        $text = "# HELP {$name} {$help}\n# TYPE {$name} gauge\n";

        foreach ($family->samples as [$labels, $value]) {
            // Valid UTF-8: Prometheus rejects the whole scrape otherwise.
            $pairs = array_map(fn (string $label, string $labelValue) => $label.'="'.str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], mb_scrub($labelValue, 'UTF-8')).'"', array_keys($labels), $labels);
            $value = match (true) {
                is_int($value) => (string) $value,
                is_nan($value) => 'NaN',
                is_infinite($value) => $value > 0 ? '+Inf' : '-Inf',
                // Every digit, whatever the `precision` ini setting.
                default => var_export($value, true),
            };
            $text .= $name.($pairs === [] ? '' : '{'.implode(',', $pairs).'}')." {$value}\n";
        }

        return $text;
    }

    /**
     * One report for the failures seen here: reports are throttled to one a minute, so a second one would be lost.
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
