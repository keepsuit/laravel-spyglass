<?php

namespace Keepsuit\Spyglass\Modules\Logs;

use Carbon\CarbonInterface;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Agent\Reports;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Http\Controllers\LogsController;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;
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

    public function alerts(): array
    {
        return [new Condition('critical', $this->criticalMessages(...), enabledByDefault: false)];
    }

    /**
     * Log messages at `critical` or above since `$since`, by fingerprint.
     *
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function criticalMessages(array $fingerprints, CarbonInterface $since, int $limit): array
    {
        $results = array_fill_keys($fingerprints, false);
        $minutes = (int) round($since->diffInMinutes(Date::now()));

        foreach (app(LogQueries::class)->messages(['critical', 'alert', 'emergency'], $since, $fingerprints, $limit) as $row) {
            $level = ucfirst((string) data_get($row, 'level'));
            $message = Text::firstLine(data_get($row, 'message'), 100);

            $results[(string) data_get($row, 'fingerprint')] = new Alert(
                subject: "{$level} log: {$message}",
                resolved: "{$level} log quiet for {$minutes} minutes: {$message}",
                // Entries are throttled to one a minute per message, scope and source.
                lines: ["Entries in the last {$minutes} minutes: at least ".data_get($row, 'count')],
                path: 'logs/'.data_get($row, 'id'),
            );
        }

        return $results;
    }
}
