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
        Route::get('/', fn () => Widget::page('Hooks', []));
        Route::post('ping', fn () => ['pong' => true])->name('ping');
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
