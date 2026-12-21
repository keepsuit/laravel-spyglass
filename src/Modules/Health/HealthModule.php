<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Alerts\Severity;
use Keepsuit\Spyglass\Http\Controllers\HealthController;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Status\Summary;
use Keepsuit\Spyglass\Support\Text;

/**
 * Checks run when the dashboard asks for them, through `HealthQueries`. The only thing it stores is the security
 * advisories of the installed packages, refreshed daily by `spyglass:advisories` while its `advisories.enabled` option
 * is on. Not on the overview: its checks can take seconds when a service is down, and the overview refreshes every
 * minute.
 *
 * @internal
 */
class HealthModule extends Module
{
    public static function name(): string
    {
        return 'health';
    }

    public function routes(): void
    {
        Route::get('/', [HealthController::class, 'index']);
    }

    public function status(CarbonInterface $since): Summary
    {
        $all = app(HealthQueries::class)->checks();
        $checks = array_values(array_filter($all, fn (array $check) => in_array($check['status'], ['warning', 'error'], true)));
        $summary = Summary::of('failing checks', count($checks), array_map(fn (array $check) => array_intersect_key($check, array_flip(['key', 'label', 'status', 'value', 'message'])), $checks));

        if (! Advisories::enabled()) {
            return $summary;
        }

        $advisories = app(Advisories::class)->forDisplay($all);

        return new Summary($summary->summary, $summary->count, items: $summary->items, details: ['advisories' => $advisories === null ? Advisories::UNREADABLE : [
            'count' => count($advisories),
            'items' => array_map(self::reportItem(...), array_slice($advisories, 0, Summary::LISTED)),
        ]]);
    }

    /**
     * An advisory as the agent reports list it.
     *
     * @param  array{package: string, installed_version: string, advisory_id: string, cve: ?string, title: string, affected_versions: string, severity: ?string, link: ?string, first_seen_at: string}  $advisory
     * @return array<string, mixed>
     */
    public static function reportItem(array $advisory): array
    {
        return [
            'package' => $advisory['package'],
            'installed_version' => $advisory['installed_version'],
            'advisory_id' => $advisory['advisory_id'],
            'cve' => $advisory['cve'],
            'title' => $advisory['title'],
            'affected_versions' => $advisory['affected_versions'],
            'severity' => $advisory['severity'],
            'link' => $advisory['link'],
            'first_seen_at' => Text::iso($advisory['first_seen_at']),
        ];
    }

    public function metrics(): array
    {
        $samples = [];

        foreach (app(SharedChecks::class)->checks() as $check) {
            foreach (['ok', 'info', 'warning', 'error'] as $status) {
                $samples[] = [['check' => $check['key'], 'status' => $status], $check['status'] === $status ? 1 : 0];
            }
        }

        return [new Family('health_check_status', 'Status of each health check, 1 for the current one.', $samples)];
    }

    public function alerts(): array
    {
        return [
            new Condition('error', $this->checksInError(...), grace: 1),
            ...(Advisories::enabled() ? [new Condition('advisories', $this->advisories(...), severity: Severity::Digest)] : []),
        ];
    }

    /**
     * Each stored advisory, by fingerprint.
     *
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function advisories(array $fingerprints): array
    {
        $results = array_fill_keys($fingerprints, false);

        foreach (app(Advisories::class)->all() as $advisory) {
            $results[$advisory['fingerprint']] = new Alert(
                subject: "Security advisory for {$advisory['package']}: {$advisory['title']}",
                resolved: "Advisory no longer applies to {$advisory['package']}: {$advisory['title']}",
                // The severity, last, is the only line that can be missing.
                lines: array_filter([
                    "Installed version: {$advisory['installed_version']}",
                    "Affected versions: {$advisory['affected_versions']}",
                    $advisory['severity'] === null ? null : "Severity: {$advisory['severity']}",
                ]),
                path: 'health',
            );
        }

        return $results;
    }

    /**
     * Checks in error. A warning, such as a skipped check, is unknown.
     *
     * @return array<string, Alert|false>
     */
    protected function checksInError(): array
    {
        $results = [];

        foreach (app(HealthQueries::class)->checks() as $check) {
            if ($check['status'] !== 'warning') {
                $results[$check['key']] = $check['status'] === 'error' ? new Alert(
                    subject: "Health check in error: {$check['label']}",
                    resolved: "Health check recovered: {$check['label']}",
                    lines: array_filter([Text::firstLine($check['message'])]),
                    path: 'health',
                ) : false;
            }
        }

        return $results;
    }
}
