<?php

namespace Keepsuit\Spyglass\Modules\Exceptions;

use BadMethodCallException;
use Carbon\CarbonInterface;
use Error;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Keepsuit\Spyglass\Alerts\Alert;
use Keepsuit\Spyglass\Alerts\Condition;
use Keepsuit\Spyglass\Dashboard\Widget;
use Keepsuit\Spyglass\Facades\Spyglass;
use Keepsuit\Spyglass\Http\Controllers\ExceptionsController;
use Keepsuit\Spyglass\Metrics\Family;
use Keepsuit\Spyglass\Modules\HttpCalls\CallRecorder;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Status\Summary;
use Keepsuit\Spyglass\Support\Buckets;
use Keepsuit\Spyglass\Support\ExceptionFingerprint;
use Keepsuit\Spyglass\Support\SafeMessage;
use Keepsuit\Spyglass\Support\Sources;
use Keepsuit\Spyglass\Support\Text;
use Laravel\SerializableClosure\Support\ClosureStream;
use Throwable;
use WeakMap;

/**
 * @internal
 */
class ExceptionsModule extends Module
{
    public const string GROUPS = Sources::GROUPS;

    public const string OCCURRENCES = Sources::ENTRIES;

    public const string NOTE = 'Recorded occurrences: at most one a minute per exception and scope.';

    protected const int MAX_FRAMES = 50;

    public static function name(): string
    {
        return 'exceptions';
    }

    /**
     * Static: the logs module asks without an instance, whether this module is enabled or not.
     *
     * @var WeakMap<Throwable, true>|null
     */
    protected static ?WeakMap $recorded = null;

    /** @var WeakMap<object, true> */
    protected WeakMap $handlers;

    protected Throttle $throttle;

    public function __construct()
    {
        $this->handlers = new WeakMap;
        $this->throttle = new Throttle;
    }

    /**
     * Whether the exception was recorded in this process, so its log entry can be left out.
     */
    public static function recorded(Throwable $e): bool
    {
        return isset(static::$recorded[$e]);
    }

    public function boot(): void
    {
        app()->afterResolving(ExceptionHandler::class, fn (object $handler) => $this->register($handler));

        // Also a handler swapped with `instance()`, which fires no resolving callback. Resolves the bound one now.
        $handler = app()->rebinding(ExceptionHandler::class, fn ($app, object $handler) => $this->register($handler));

        if (is_object($handler)) {
            $this->register($handler);
        }
    }

    /**
     * A callback, not an event, so `dontReport` and `shouldReport` apply. It returns nothing, so reporting goes on.
     * Not `instanceof Handler`: decorators such as Collision's console handler forward `reportable()`, some through `__call()`.
     */
    protected function register(object $handler): void
    {
        if (isset($this->handlers[$handler]) || ! is_callable([$handler, 'reportable'])) {
            return;
        }

        try {
            $handler->reportable(function (Throwable $e): void {
                $this->record($e);
            });
        } catch (Error|BadMethodCallException) {
            // `__call()` can forward to a handler without `reportable()`, as `Exceptions::fake()` after `withoutExceptionHandling()`.
            return;
        }

        $this->handlers[$handler] = true;
    }

    protected function record(Throwable $e): void
    {
        if (Spyglass::isIgnoring() || static::recorded($e)) {
            return;
        }

        static::$recorded ??= new WeakMap;
        static::$recorded[$e] = true;

        // Guarded: the cache, the auth guard and the context resolver run application code that can report in turn.
        $entry = Spyglass::ignore(function () use ($e) {
            try {
                $fingerprint = ExceptionFingerprint::for($e);
                [$file, $line] = ExceptionFingerprint::location($e);
                $now = Spyglass::stamp(Date::now());
                $message = $this->message($e);
                $source = app(Sources::class)->current($e);

                return [
                    'fingerprint' => $fingerprint,
                    'source' => $source,
                    'group' => ['tag' => Text::clip($e::class, 255), 'message' => $message, 'data' => json_encode(['file' => Text::clip($file), 'line' => $line], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)],
                    'now' => $now,
                    'occurrence' => $this->throttle->acquire('spyglass:exception:'.sha1($fingerprint.'|'.$source['scope'])) ? [
                        'kind' => 'exceptions',
                        'fingerprint' => $fingerprint,
                        'recorded_at' => $now,
                        'message' => $message,
                        'body' => json_encode(['trace' => $this->trace($e), 'cause' => $this->cause($e)], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                        'user_id' => $this->userId(),
                        'ref' => CallRecorder::ref($e),
                        ...Arr::except($source, 'name'),
                    ] : null,
                ];
            } catch (Throwable $failure) {
                Spyglass::report('Spyglass failed to record an exception', $failure);

                return null;
            }
        });

        if ($entry === null) {
            return;
        }

        // A group stays resolved until an occurrence newer than its resolution: see `ExceptionQueries`.
        Spyglass::upsert(
            self::GROUPS,
            ['kind' => 'exceptions', 'fingerprint' => $entry['fingerprint'], 'source_type' => '', 'source_hash' => ''],
            values: $entry['group'],
            increment: ['count' => 1],
            max: ['last_seen_at' => $entry['now']],
            min: ['first_seen_at' => $entry['now']],
        );

        app(Sources::class)->count('exceptions', $entry['fingerprint'], $entry['source']);

        if ($entry['occurrence'] !== null) {
            Spyglass::insert(self::OCCURRENCES, $entry['occurrence']);
        }
    }

    /**
     * @return array{class: string, message: string}|null
     */
    protected function cause(Throwable $e): ?array
    {
        $cause = null;

        // Bounded: a chain can loop when an exception is set as its own previous through reflection. Not past a
        // query error: what it wraps is the driver error, whose message can hold the data.
        for ($previous = $e instanceof QueryException ? null : $e->getPrevious(), $depth = 0; $previous !== null && $depth < 50 && ! $cause instanceof QueryException; $previous = $previous->getPrevious(), $depth++) {
            $cause = $previous;
        }

        return $cause === null ? null : ['class' => Text::clip($cause::class, 255), 'message' => $this->message($cause)];
    }

    protected function message(Throwable $e): string
    {
        return Text::clip(SafeMessage::of($e));
    }

    protected function userId(): ?string
    {
        try {
            $id = Auth::id();

            return $id === null ? null : Text::clip((string) $id, 191);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Location and callee of each frame, starting with the throw site, which `getTrace()` leaves out: its function
     * is the one containing it. Arguments are left out: they can hold anything.
     *
     * @return list<array{file: ?string, line: ?int, function: ?string}>
     */
    protected function trace(Throwable $e): array
    {
        $trace = array_slice($e->getTrace(), 0, self::MAX_FRAMES);
        $frames = [];

        // Thrown inside a native function, the first trace frame already is the throw site.
        if ($e->getFile() !== ($trace[0]['file'] ?? null) || $e->getLine() !== ($trace[0]['line'] ?? null)) {
            $frames[] = ['file' => Text::clip($this->relative($e->getFile()), 255), 'line' => $e->getLine(), 'function' => $this->callee($trace[0] ?? null)];
        }

        foreach ($trace as $frame) {
            $frames[] = [
                'file' => isset($frame['file']) ? Text::clip($this->relative($frame['file']), 255) : null,
                'line' => $frame['line'] ?? null,
                'function' => $this->callee($frame),
            ];
        }

        return array_slice($frames, 0, self::MAX_FRAMES);
    }

    /**
     * @param  array<string, mixed>|null  $frame
     */
    protected function callee(?array $frame): ?string
    {
        if ($frame === null) {
            return null;
        }

        // A closure's name embeds its file name, which for a queued closure is its source code.
        $function = str_contains($frame['function'], ClosureStream::STREAM_PROTO.'://') ? '{closure}' : $frame['function'];

        return Text::clip(($frame['class'] ?? '').($frame['type'] ?? '').$function, 255);
    }

    protected function relative(string $file): string
    {
        // A queued closure's file name is its source code.
        if (str_starts_with($file, ClosureStream::STREAM_PROTO.'://')) {
            return ClosureStream::STREAM_PROTO.'://';
        }

        $file = str_replace('\\', '/', $file);
        $base = rtrim(str_replace('\\', '/', base_path()), '/').'/';

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : $file;
    }

    public function prunable(): array
    {
        return [
            self::OCCURRENCES => ['column' => 'recorded_at', 'retention' => 'occurrences', 'kind' => 'exceptions'],
            // Once its last occurrence is past retention, a group has none left to show, nor do its sources.
            self::GROUPS => ['column' => 'last_seen_at', 'retention' => 'occurrences', 'kind' => 'exceptions'],
        ];
    }

    /**
     * Groups resolved longer ago than the `resolved_groups` retention, with no occurrence since, and their sources.
     */
    public function prune(): array
    {
        $days = static::config('retention.resolved_groups');

        if (! is_numeric($days)) {
            return [];
        }

        $resolvedBefore = Date::now('UTC')->subDays((int) $days)->toDateTimeString();
        $resolved = fn (Builder $query) => $query->where('source_type', '')
            ->where('resolved_at', '<', $resolvedBefore)
            ->whereColumn('last_seen_at', '<=', 'resolved_at');
        $groups = fn () => Spyglass::connection()->table(self::GROUPS)->where('kind', 'exceptions');
        $deleted = 0;

        do {
            // Under SQLite's 999 bound parameters, with the other bindings of the delete.
            $fingerprints = $groups()->where($resolved)->limit(900)->pluck('fingerprint')->all();

            if ($fingerprints === []) {
                break;
            }

            // Checked again: an occurrence stored since the read reopens its group.
            $deleted += $groups()->whereIn('fingerprint', $fingerprints)->where($resolved)->delete();
            $gone = array_diff($fingerprints, $groups()->whereIn('fingerprint', $fingerprints)->where('source_type', '')->pluck('fingerprint')->all());

            // A group recreated later must not inherit the counts of its sources.
            // ponytail: a group reopened between these two statements loses its sources; lock per group if it matters.
            $deleted += $gone === [] ? 0 : $groups()->whereIn('fingerprint', $gone)->where('source_type', '!=', '')->delete();
        } while (count($fingerprints) === 900);

        return [self::GROUPS.' (exception, resolved)' => $deleted];
    }

    public function routes(): void
    {
        Route::get('/', [ExceptionsController::class, 'index']);
        Route::get('{fingerprint}', [ExceptionsController::class, 'show'])->name('show');
        Route::post('{fingerprint}/resolve', [ExceptionsController::class, 'resolve'])->name('resolve');
        Route::post('{fingerprint}/reopen', [ExceptionsController::class, 'reopen'])->name('reopen');
    }

    public function overview(): array
    {
        $queries = app(ExceptionQueries::class);
        $unresolved = $queries->groups(['status' => 'unresolved'], perPage: Widget::COUNTED);
        $count = count($unresolved->items());

        return [
            'metrics' => [Widget::metric('unresolved_exceptions', 'Unresolved exceptions', Text::count($count, $unresolved->hasMorePages()), link: 'exceptions?status=unresolved', tone: $count > 0 ? 'error' : 'ok')],
            'group' => Widget::group('exceptions', 'Exceptions', [
                self::chart($queries->hourly($from = Buckets::start(24, Buckets::HOUR)), $from, 'Recorded in 24h'),
                Widget::table('unresolved', 'Unresolved', [
                    Widget::field('class', 'Class'),
                    Widget::field('message', 'Message'),
                    Widget::field('count', 'Count', 'number'),
                    Widget::field('last_seen_at', 'Last seen at', 'datetime'),
                ], array_map(self::row(...), app(\Keepsuit\Spyglass\Spyglass::class)->withScopeLabels(array_slice($unresolved->items(), 0, Widget::LISTED))),
                    link: 'exceptions/{fingerprint}', empty: 'No unresolved exceptions.'),
            ], more: 'exceptions?status=unresolved', width: 'half'),
        ];
    }

    public function status(CarbonInterface $since): Summary
    {
        $queries = app(ExceptionQueries::class);
        $groups = $queries->groups(['from' => $since, 'status' => 'unresolved'], perPage: Summary::COUNTED);
        $listed = array_slice($groups->items(), 0, Summary::LISTED);
        $minutes = $queries->activeMinutes(array_map(fn (object $group) => (string) data_get($group, 'fingerprint'), $listed));

        return Summary::of(
            'unresolved exceptions',
            count($groups->items()),
            array_map(fn (object $group) => self::reportItem($group, $minutes[data_get($group, 'fingerprint')]), $listed),
            $groups->hasMorePages(),
            'spyglass:exceptions --unresolved',
        );
    }

    /**
     * Recorded occurrences as bars.
     *
     * @param  list<array<string, mixed>>  $rows  as `ExceptionQueries::hourly()`
     * @return array<string, mixed>
     */
    public static function chart(array $rows, CarbonInterface $from, string $label = 'Recorded exceptions'): array
    {
        return Widget::series('recorded', $label, 'bucket', [['key' => 'count', 'label' => 'Exceptions', 'tone' => 'error']],
            Buckets::fill($rows, $from, Buckets::HOUR, ['count']), ['range', 'class', 'scope'], style: 'bars', note: self::NOTE, step: Buckets::HOUR);
    }

    /**
     * A group as the dashboard lists it.
     *
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    public static function row(array $group): array
    {
        return [
            ...$group,
            'location' => $group['file'] === null ? null : "{$group['file']}:{$group['line']}",
            'status' => $group['resolved_at'] === null ? 'unresolved' : 'resolved',
            'ongoing' => $group['ongoing'] ? 'ongoing' : null,
            'interval' => $group['interval'] === null ? null : Text::interval($group['interval']),
        ];
    }

    /**
     * A group as an agent report lists it.
     *
     * @param  int|null  $activeMinutes  as `ExceptionQueries::activeMinutes()`, null when not read
     * @return array<string, mixed>
     */
    public static function reportItem(object $group, ?int $activeMinutes): array
    {
        $file = data_get($group, 'file');

        return [
            'fingerprint' => data_get($group, 'fingerprint'),
            'class' => data_get($group, 'class'),
            'message' => Text::excerpt(data_get($group, 'message')),
            'location' => $file === null ? null : $file.':'.data_get($group, 'line'),
            'count' => (int) data_get($group, 'count'),
            'status' => data_get($group, 'resolved_at') === null ? 'unresolved' : 'resolved',
            'ongoing' => (bool) data_get($group, 'ongoing'),
            'interval' => data_get($group, 'interval'),
            'active_minutes' => $activeMinutes,
            'first_seen_at' => Text::iso(data_get($group, 'first_seen_at')),
            'last_seen_at' => Text::iso(data_get($group, 'last_seen_at')),
            'resolved_at' => Text::iso(data_get($group, 'resolved_at')),
        ];
    }

    public function metrics(): array
    {
        return [new Family('exception_groups_unresolved', 'Unresolved exception groups.', [[[], app(ExceptionQueries::class)->countUnresolved()]])];
    }

    public function alerts(): array
    {
        return [new Condition('new', $this->newGroups(...), recovery: false)];
    }

    /**
     * New or reopened exception groups, failing until resolved.
     *
     * @param  list<string>  $fingerprints  failing so far
     * @return array<string, Alert|false>
     */
    protected function newGroups(array $fingerprints, CarbonInterface $since, int $limit): array
    {
        return Alert::forKeys($fingerprints, app(ExceptionQueries::class)->unresolved($since, $fingerprints, $limit), 'fingerprint', function (object $group, string $fingerprint) {
            $class = (string) data_get($group, 'class');
            $file = data_get($group, 'file');
            $resolvedAt = data_get($group, 'resolved_at');

            return new Alert(
                subject: ($resolvedAt === null ? 'New' : 'Reopened')." exception: {$class}",
                resolved: "Exception resolved: {$class}",
                lines: array_values(array_filter([
                    Text::firstLine(data_get($group, 'message')),
                    $file === null ? null : 'Location: '.$file.':'.data_get($group, 'line'),
                    'Occurrences: '.data_get($group, 'count'),
                    'Last seen: '.Text::datetime(data_get($group, 'last_seen_at')),
                ])),
                path: 'exceptions/'.rawurlencode($fingerprint),
                prompt: 'exceptions/'.rawurlencode($fingerprint).'?format=agent-markdown',
                // The resolution it reopened: another one means it was resolved and reopened again.
                episode: $resolvedAt === null ? null : (string) $resolvedAt,
                activeAt: Date::parse((string) data_get($group, 'last_seen_at'), 'UTC'),
            );
        });
    }
}
