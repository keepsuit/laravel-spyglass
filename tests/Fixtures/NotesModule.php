<?php

namespace Keepsuit\Spyglass\Tests\Fixtures;

use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Modules\Module;

/**
 * A custom module built on the public API only: it stores its entries in the shared `spyglass_entries` table.
 */
class NotesModule extends Module
{
    public static function name(): string
    {
        return 'notes';
    }

    public function routes(): void
    {
        Route::get('/', static fn () => Widget::page('Notes', [
            Widget::metric('notes_count', 'Notes', self::entries()->count()),
        ]));

        Route::post('/', static function (Request $request) {
            Spyglass::insert('spyglass_entries', [
                'kind' => 'notes',
                'signature' => sha1($request->string('text')),
                'recorded_at' => Date::now('UTC')->format('Y-m-d H:i:s.v'),
                'message' => $request->string('text'),
            ]);

            return ['recorded' => true];
        });

        // Called from outside the dashboard, without a session. Laravel 13 renamed the CSRF middleware.
        Route::post('inbox', static fn () => ['received' => true])
            ->withoutMiddleware(class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : ValidateCsrfToken::class);
    }

    public function overview(): array
    {
        return ['metrics' => [Widget::metric('notes_count', 'Notes', self::entries()->count())]];
    }

    public function status(CarbonInterface $since): ?array
    {
        $count = self::entries()->where('recorded_at', '>=', $since->copy()->utc())->count();

        return ['summary' => "{$count} notes", 'count' => $count, 'has_more' => false, 'items' => []];
    }

    public function prunable(): array
    {
        return ['spyglass_entries' => ['column' => 'recorded_at', 'retention' => 'entries', 'kind' => 'notes']];
    }

    protected static function entries(): Builder
    {
        return DB::connection(Spyglass::connectionName())->table('spyglass_entries')->where('kind', 'notes');
    }
}
