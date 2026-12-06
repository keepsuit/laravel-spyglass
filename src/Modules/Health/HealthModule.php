<?php

namespace Keepsuit\Spyglass\Modules\Health;

use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Http\Controllers\HealthController;
use Keepsuit\Spyglass\Modules\Module;

/**
 * Stores nothing: checks run when the dashboard asks for them, through `HealthQueries`. Not on the overview: its
 * checks can take seconds when a service is down, and the overview refreshes every minute.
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
}
