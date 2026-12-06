<?php

namespace Keepsuit\Spyglass\Modules\Logs;

use Carbon\CarbonInterface;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Http\Controllers\LogsController;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Support\Sources;
use Monolog\Logger;

/**
 * @internal
 */
class LogsModule extends Module
{
    public const string ENTRIES = Sources::ENTRIES;

    public static function name(): string
    {
        return 'logs';
    }

    public function boot(): void
    {
        $handler = null;

        Log::extend('spyglass', function () use (&$handler) {
            return new Logger('spyglass', [$handler = new LogHandler(LogsModule::config('level', 'warning'))]);
        });

        // A worker or an Octane server runs many lifecycles in one process. Sync jobs belong to the dispatching one.
        Event::listen([JobProcessing::class, ScheduledTaskStarting::class, 'Laravel\Octane\Events\RequestReceived'], function (mixed $event = null) use (&$handler) {
            if (! ($event instanceof JobProcessing && $event->job instanceof SyncJob)) {
                $handler?->startLifecycle();
            }
        });
    }

    public function prunable(): array
    {
        return [
            self::ENTRIES => ['column' => 'recorded_at', 'retention' => 'entries', 'kind' => 'log'],
            Sources::GROUPS => ['column' => 'last_seen_at', 'retention' => 'entries', 'kind' => 'log'],
        ];
    }

    /**
     * The key of a log message among the sources: its level and its stored message.
     */
    public static function signature(string $level, string $message): string
    {
        return sha1($level.'|'.$message);
    }

    public function routes(): void
    {
        Route::get('/', [LogsController::class, 'index']);
        Route::get('{id}', [LogsController::class, 'show'])->whereNumber('id')->name('show');
    }

    public function overview(): array
    {
        return app(LogsController::class)->overview();
    }

    public function status(CarbonInterface $since): array
    {
        $reports = app(Reports::class);

        return $reports->summary('warning+ log entries', $reports->logs($since, limit: Reports::MAX_LIMIT), 'spyglass:logs');
    }
}
