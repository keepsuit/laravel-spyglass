<?php

namespace Keepsuit\Spyglass\Modules\RequestTraces;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Http\Controllers\RequestTracesController;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Support\Sources;

/**
 * @internal
 */
class RequestTracesModule extends Module
{
    public const string ENTRIES = Sources::ENTRIES;

    /** Also in the config file: a published entry that leaves them out must still mask and prune. */
    protected const array DEFAULTS = [
        'retention' => ['traces' => 1],
        'mask_headers' => ['authorization', 'cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token', 'php-auth-pw'],
        'mask_keys' => ['password', 'password_confirmation', 'current_password', 'token', 'secret', '_token'],
    ];

    public static function config(string $key, mixed $default = null): mixed
    {
        return parent::config($key, $default ?? data_get(self::DEFAULTS, $key));
    }

    public static function name(): string
    {
        return 'request-traces';
    }

    public function boot(): void
    {
        $recorder = new TraceRecorder;

        Event::listen(RouteMatched::class, $recorder->routeMatched(...));
        Event::listen(QueryExecuted::class, $recorder->queryExecuted(...));
        Event::listen(MessageLogged::class, $recorder->messageLogged(...));
        Event::listen(ResponseReceived::class, $recorder->responseReceived(...));
        Event::listen(ConnectionFailed::class, $recorder->connectionFailed(...));
        Event::listen(MessageSent::class, $recorder->messageSent(...));
        Event::listen(JobQueued::class, $recorder->jobQueued(...));
        Event::listen(RequestHandled::class, $recorder->requestHandled(...));
        Event::listen('Laravel\Octane\Events\RequestReceived', $recorder->reset(...));
        // Registered before Spyglass's own terminating flush, so the kept trace is in that flush.
        app()->terminating($recorder->terminate(...));
    }

    public function routes(): void
    {
        Route::get('/', [RequestTracesController::class, 'index']);
        Route::get('{uuid}', [RequestTracesController::class, 'show'])->name('show');
        Route::post('rules', [RequestTracesController::class, 'storeRule'])->name('rules.store');
        Route::post('rules/{id}/delete', [RequestTracesController::class, 'deleteRule'])->name('rules.delete');
    }

    public function prunable(): array
    {
        return [
            self::ENTRIES => ['column' => 'recorded_at', 'retention' => 'traces', 'kind' => 'request-trace'],
            // Expired rules stay listed for a while.
            TraceRules::TABLE => ['column' => 'expires_at', 'retention' => 'traces'],
        ];
    }
}
