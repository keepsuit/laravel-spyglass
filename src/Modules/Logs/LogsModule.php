<?php

namespace Keepsuit\Spyglass\Modules\Logs;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Http\Controllers\LogsController;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Status\Summary;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\EntryCap;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;
use Monolog\Logger;

/**
 * @internal
 */
class LogsModule extends Module
{
    public const string ENTRIES = Sources::ENTRIES;

    /** PSR-3 levels, least severe first. */
    public const array LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    public const array TONES = [
        'emergency' => 'error', 'alert' => 'error', 'critical' => 'error', 'error' => 'error',
        'warning' => 'warning', 'notice' => 'info', 'info' => 'info', 'debug' => 'info',
    ];

    public const string NOTE = 'Recorded entries: at most one a minute per message and source.';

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

        EntryCap::onLifecycle(function () use (&$handler) {
            $handler?->startLifecycle();
        });
    }

    public function prunable(): array
    {
        return [
            self::ENTRIES => ['column' => 'recorded_at', 'retention' => 'entries', 'kind' => 'logs'],
            Sources::GROUPS => ['column' => 'last_seen_at', 'retention' => 'entries', 'kind' => 'logs'],
        ];
    }

    /**
     * The key of a log message among the sources: its level and its stored message.
     */
    public static function fingerprint(string $level, string $message): string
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
        $queries = app(LogQueries::class);
        $entries = $queries->entries(['from' => now()->subDay()], perPage: Widget::COUNTED);

        return [
            'metrics' => [Widget::metric('log_entries', 'Log entries in 24h', Text::count(count($entries->items()), $entries->hasMorePages()), link: 'logs')],
            'group' => Widget::group('logs', 'Logs', [
                self::chart($queries->hourly($from = Buckets::start(24, Buckets::HOUR)), $from, 'Recorded in 24h'),
                Widget::table('latest_logs', 'Latest entries', [
                    Widget::field('level', 'Level', 'status', self::TONES),
                    Widget::field('message', 'Message'),
                    Widget::field('logged_at', 'Logged at', 'datetime'),
                ], app(Spyglass::class)->withScopeLabels(array_slice($entries->items(), 0, Widget::LISTED)), link: 'logs/{id}', empty: 'No log entries in the last 24 hours.'),
            ], more: 'logs', width: 'half'),
        ];
    }

    public function status(CarbonInterface $since): Summary
    {
        $entries = app(LogQueries::class)->entries(['from' => $since, 'levels' => array_slice(self::LEVELS, (int) array_search('warning', self::LEVELS, true))], perPage: Summary::COUNTED);

        return Summary::of(
            'warning+ log entries',
            count($entries->items()),
            array_map(self::reportItem(...), app(Spyglass::class)->withScopeLabels(array_slice($entries->items(), 0, Summary::LISTED))),
            $entries->hasMorePages(),
            'spyglass:logs',
        );
    }

    /**
     * Recorded entries as bars, levels folded into their tone.
     *
     * @param  list<array<string, mixed>>  $rows  as `LogQueries::hourly()`
     * @return array<string, mixed>
     */
    public static function chart(array $rows, CarbonInterface $from, string $label = 'Recorded log entries'): array
    {
        $hours = Buckets::fill($rows, $from, Buckets::HOUR, array_keys(self::TONES));
        $lines = ['error' => 'Errors', 'warning' => 'Warnings', 'info' => 'Notices'];

        $points = array_map(function (array $hour) use ($lines) {
            $point = ['bucket' => $hour['bucket'], ...array_fill_keys(array_keys($lines), 0)];

            foreach (self::TONES as $level => $tone) {
                $point[$tone] += $hour[$level] ?? 0;
            }

            return $point;
        }, $hours);

        return Widget::series('recorded', $label, 'bucket', array_map(
            fn (string $tone, string $label) => ['key' => $tone, 'label' => $label, 'tone' => $tone], array_keys($lines), $lines,
        ), $points, ['range', 'level', 'scope'], style: 'bars', note: self::NOTE, step: Buckets::HOUR);
    }

    /**
     * An entry, with its scope label, as an agent report lists it.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function reportItem(array $entry): array
    {
        return [
            'id' => (int) $entry['id'],
            'logged_at' => Text::iso($entry['logged_at']),
            'level' => $entry['level'],
            'message' => Text::excerpt($entry['message']),
            'source_type' => $entry['source_type'],
            'source' => $entry['source'],
            'scope' => $entry['scope'],
            'scope_label' => $entry['scope_label'],
            'log_context' => Text::excerpt($entry['log_context']),
        ];
    }

    public function alerts(): array
    {
        return [new Condition('critical', $this->criticalMessages(...), enabledByDefault: false, recovery: false, events: $this->criticalCounts(...), cooldown: 1440)];
    }

    /**
     * Log messages at `critical` or above since `$since`, by fingerprint.
     *
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function criticalMessages(array $fingerprints, CarbonInterface $since, int $limit): array
    {
        $minutes = Text::minutesSince($since);

        return Alert::forKeys($fingerprints, app(LogQueries::class)->messages(['critical', 'alert', 'emergency'], $since, $fingerprints, $limit), 'fingerprint', function (object $row) use ($minutes) {
            $level = ucfirst((string) data_get($row, 'level'));
            $message = Text::firstLine(data_get($row, 'message'), 100);

            return new Alert(
                subject: "{$level} log: {$message}",
                resolved: "{$level} log quiet for {$minutes}: {$message}",
                // Entries are throttled to one a minute per message, scope and source.
                lines: ["Entries in the last {$minutes}: at least ".data_get($row, 'count')],
                path: 'logs/'.data_get($row, 'id'),
            );
        });
    }

    /**
     * @return list<string>
     */
    protected function criticalCounts(CarbonInterface $since): array
    {
        // Entries are throttled to one a minute per message, scope and source.
        return array_map(fn (object $row) => ucfirst((string) data_get($row, 'level')).' log: '.Text::firstLine(data_get($row, 'message'), 100).': at least '.data_get($row, 'count').' entries', app(LogQueries::class)->messages(['critical', 'alert', 'emergency'], $since));
    }
}
