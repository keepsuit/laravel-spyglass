<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Http\Controllers\HealthController;
use Keepsuit\Spyglass\Modules\Module;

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
}
