<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Carbon\CarbonInterface;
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
        Route::get('/', fn () => Widget::page('Hooks', []));
        Route::get('details', fn () => Widget::page('Hook details', []));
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
