<?php

namespace Keepsuit\Spyglass\Modules\HttpCalls;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Http\Controllers\HttpCallsController;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Spyglass;
use Keepsuit\Spyglass\Status\Summary;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\Candidates;
use Keepsuit\Spyglass\Support\EntryCap;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;

/**
 * @internal
 */
class HttpCallsModule extends Module
{
    public const string ENTRIES = Sources::ENTRIES;

    public const string NOTE = 'Recorded failed calls: at most one a minute per call group, scope and source.';

    public static function name(): string
    {
        return 'http-calls';
    }

    public static function label(): string
    {
        return 'HTTP calls';
    }

    public function boot(): void
    {
        $recorder = new CallRecorder;

        Event::listen(ResponseReceived::class, $recorder->responseReceived(...));
        Event::listen(ConnectionFailed::class, $recorder->connectionFailed(...));
        EntryCap::onLifecycle($recorder->cap->restart(...));
    }

    /**
     * The key of a call group: its method, host and status (`connection` for a connection failure).
     */
    public static function fingerprint(string $method, string $host, string $status): string
    {
        return sha1("{$method}|{$host}|{$status}");
    }

    public function prunable(): array
    {
        return [
            self::ENTRIES => ['column' => 'recorded_at', 'retention' => 'calls', 'kind' => 'http-calls'],
            Sources::GROUPS => ['column' => 'last_seen_at', 'retention' => 'calls', 'kind' => 'http-calls'],
        ];
    }

    public function routes(): void
    {
        Route::get('/', [HttpCallsController::class, 'index']);
        Route::get('{id}', [HttpCallsController::class, 'show'])->whereNumber('id')->name('show');
    }

    public function overview(): array
    {
        $queries = app(HttpCallQueries::class);
        $calls = $queries->calls(['from' => now()->subDay()], perPage: Widget::COUNTED);
        $rows = array_map(self::row(...), app(Spyglass::class)->withScopeLabels(array_slice($calls->items(), 0, Widget::LISTED)));

        return [
            'metrics' => [Widget::metric('failed_http_calls', 'Failed HTTP calls in 24h', Text::count(count($calls->items()), $calls->hasMorePages()), link: 'http-calls')],
            'group' => Widget::group('http-calls', 'HTTP calls', [
                self::chart($queries->hourly($from = Buckets::start(24, Buckets::HOUR)), $from, 'Recorded in 24h'),
                Widget::table('latest_http_calls', 'Latest failed calls', [
                    Widget::field('status', 'Status', 'tag', self::tones($rows)),
                    Widget::field('call', 'Call'),
                    Widget::field('called_at', 'Called at', 'datetime'),
                ], $rows, link: 'http-calls/{id}', empty: 'No failed HTTP calls in the last 24 hours.'),
            ], more: 'http-calls', width: 'half'),
        ];
    }

    public function status(CarbonInterface $since): Summary
    {
        $calls = app(HttpCallQueries::class)->calls(['from' => $since], perPage: Summary::COUNTED);

        return Summary::of(
            'failed HTTP calls',
            count($calls->items()),
            array_map(self::reportItem(...), app(Spyglass::class)->withScopeLabels(array_slice($calls->items(), 0, Summary::LISTED))),
            $calls->hasMorePages(),
            'spyglass:http-calls',
        );
    }

    /**
     * Recorded failed calls as bars: server errors and connection failures, and client errors.
     *
     * @param  list<array<string, mixed>>  $rows  as `HttpCallQueries::hourly()`
     * @return array<string, mixed>
     */
    public static function chart(array $rows, CarbonInterface $from, string $label = 'Recorded failed calls'): array
    {
        $folded = array_map(function (array $row) {
            $point = ['bucket' => $row['bucket'], 'error' => 0, 'warning' => 0];

            foreach (array_diff_key($row, ['bucket' => true]) as $status => $count) {
                $point[self::tone((string) $status)] += $count;
            }

            return $point;
        }, $rows);

        return Widget::series('recorded', $label, 'bucket', [
            ['key' => 'error', 'label' => 'Server errors and connection failures', 'tone' => 'error'],
            ['key' => 'warning', 'label' => 'Client errors', 'tone' => 'warning'],
        ], Buckets::fill($folded, $from, Buckets::HOUR, ['error', 'warning']), ['range', 'status', 'host', 'scope'], style: 'bars', note: self::NOTE, step: Buckets::HOUR);
    }

    /**
     * A failed call with the fields of its stored body: `method`, `host`, `path`, `query` and `duration_ms`. A row
     * already read keeps them.
     *
     * @param  object|array<string, mixed>  $call  as `HttpCallQueries::calls()`
     * @return array<string, mixed>
     */
    public static function row(object|array $call): array
    {
        $call = (array) $call;
        $body = json_decode((string) ($call['body'] ?? ''), true);
        $body = is_array($body) ? $body : [];

        return [
            ...array_fill_keys(['method', 'host', 'path', 'query', 'duration_ms'], null),
            ...array_diff_key($call, ['body' => true]),
            ...array_intersect_key($body, array_flip(['method', 'host', 'path', 'query', 'duration_ms'])),
        ];
    }

    /**
     * The tone of each status among `$rows`, for a `tag` field.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, string>
     */
    public static function tones(array $rows): array
    {
        $statuses = array_map(strval(...), array_unique(array_column($rows, 'status')));

        return array_combine($statuses, array_map(self::tone(...), $statuses));
    }

    protected static function tone(string $status): string
    {
        return is_numeric($status) && $status < 500 ? 'warning' : 'error';
    }

    /**
     * A failed call, with its scope label, as an agent report lists it.
     *
     * @param  array<string, mixed>  $call  as `HttpCallQueries::calls()`, or `row()`
     * @return array<string, mixed>
     */
    public static function reportItem(array $call): array
    {
        $call = self::row($call);

        return [
            'id' => (int) $call['id'],
            'called_at' => Text::iso($call['called_at']),
            'status' => $call['status'],
            'method' => $call['method'],
            'host' => $call['host'],
            'path' => $call['path'],
            'query' => $call['query'],
            'duration_ms' => $call['duration_ms'],
            'source_type' => $call['source_type'],
            'source' => $call['source'],
            'scope' => $call['scope'],
            'scope_label' => $call['scope_label'] ?? null,
        ];
    }

    public function alerts(): array
    {
        return [new Condition('failing', $this->failingGroups(...), enabledByDefault: false, recovery: false, events: $this->failedCallCounts(...))];
    }

    /**
     * Call groups with failed calls at their threshold within the last minutes, by fingerprint, failing until none
     * failed since `$since`. Thresholds are matched against the group's `{method} {host} {status}`.
     *
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function failingGroups(array $fingerprints, CarbonInterface $since, int $limit): array
    {
        $minutes = Text::minutesSince($since);
        $groups = array_map(fn (object $group) => (object) [...(array) $group, 'label' => self::groupLabel($group)], app(HttpCallQueries::class)->groups($since, $fingerprints, $limit));
        $thresholds = static::config('alerts.failing.threshold');
        $failing = array_values(array_map(fn (object $group) => (string) data_get($group, 'label'), array_filter($groups, fn (object $group) => in_array(data_get($group, 'fingerprint'), $fingerprints, true))));

        return Alert::forKeys($fingerprints, Candidates::atThreshold($groups, $failing, 'label', $thresholds), 'fingerprint', function (object $group) use ($minutes) {
            $label = (string) data_get($group, 'label');
            $id = data_get($group, 'id');

            return new Alert(
                subject: "Failing HTTP calls: {$label}",
                resolved: "HTTP calls recovered for {$minutes}: {$label}",
                // Entries are throttled to one a minute per call group, scope and source.
                lines: ["Failed calls in the last {$minutes}: at least ".data_get($group, 'count')],
                path: "http-calls/{$id}",
                prompt: "http-calls/{$id}?format=agent-markdown",
            );
        });
    }

    /**
     * The message starts with the method and the host, which hold no `/`.
     */
    protected static function groupLabel(object $group): string
    {
        return Str::before((string) data_get($group, 'message'), '/').' '.data_get($group, 'status');
    }

    /**
     * @return list<string>
     */
    protected function failedCallCounts(CarbonInterface $since): array
    {
        // Entries are throttled to one a minute per call group, scope and source.
        return array_map(fn (object $group) => self::groupLabel($group).': at least '.data_get($group, 'count').' failed calls', app(HttpCallQueries::class)->groups($since));
    }
}
