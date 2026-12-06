<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Carbon\CarbonInterface;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Modules\Module;

class HooksModule extends Module
{
    public static function name(): string
    {
        return 'hooks';
    }

    public function routes(): void
    {
        // A named route first: the root route must not be found through the names of the others.
        Route::post('ping', fn () => ['pong' => true])->name('ping');
        // One closure per line: `route:cache` cannot tell apart two closures on the same line.
        Route::prefix('/')->group(function () {
            Route::get('/', fn () => Widget::page('Hooks', []));
        });
        Route::post('/', fn () => ['posted' => true]);
        Route::get('details', fn () => Widget::page('Hook details', []));
        Route::prefix('nested')->group(function () {
            Route::get('/', fn () => Widget::page('Nested', []));
        });
        Route::match(['GET', 'POST'], 'both', fn () => ['both' => true]);
        Route::any('anything', fn () => ['any' => true]);
        Route::post('limited', fn () => ['limited' => true])->middleware(ThrottleRequests::class.':1,1');
        Route::post('session', fn () => ['session' => true])->middleware(StartSession::class);
        // Memoizes the middleware of the route before Spyglass adds its own.
        Route::post('memoized', fn () => ['memoized' => true])->gatherMiddleware();
    }

    public function overview(): array
    {
        return [
            'metrics' => [Widget::metric('hooks_count', 'Hooks', 3)],
            'group' => Widget::group('hooks', 'Hooks', []),
        ];
    }

    public function status(CarbonInterface $since): ?array
    {
        return ['summary' => '3 hooks', 'count' => 3, 'has_more' => false, 'items' => []];
    }
}
