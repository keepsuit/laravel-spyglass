<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Http\Controllers\HealthController;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Support\Text;

/**
 * Stores nothing: checks run when the dashboard asks for them, through `HealthQueries`. Not on the overview: its
 * checks can take seconds when a service is down, and the overview refreshes every minute.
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

    public function status(CarbonInterface $since): array
    {
        $checks = array_values(array_filter(app(HealthQueries::class)->checks(), fn (array $check) => in_array($check['status'], ['warning', 'error'], true)));

        return [
            'summary' => count($checks).' failing checks',
            'count' => count($checks),
            'has_more' => false,
            'items' => array_map(fn (array $check) => array_intersect_key($check, array_flip(['key', 'label', 'status', 'value', 'message'])), $checks),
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
        return [new Condition('error', $this->checksInError(...))];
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
