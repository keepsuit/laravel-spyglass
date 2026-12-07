<?php

namespace Keepsuit\Spyglass;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Support\Text;
use RuntimeException;
use Throwable;

class Spyglass
{
    use DetectsConcurrencyErrors, DetectsLostConnections;

    /** @var array<string, list<array<string, mixed>>> */
    protected array $inserts = [];

    /** @var array<string, array<string, array{key: non-empty-array<non-empty-string, mixed>, values: array<string, mixed>, increment: array<string, int|float>, max: array<string, mixed>, min: array<string, mixed>}>> */
    protected array $upserts = [];

    protected int $buffered = 0;

    /**
     * Container key bound once Spyglass has booted its modules and registered their routes.
     *
     * @internal
     */
    public const string BOOTED = 'spyglass.booted';

    protected bool $ignoring = false;

    /** Set when the storage stops answering, so the rest of the flush does not wait on it statement by statement. */
    protected bool $unavailable = false;

    protected ?int $reportedAt = null;

    /** @var (Closure(Request): bool)|null */
    protected ?Closure $authUsing = null;

    /** @var (Closure(array<string, mixed>): ?string)|null */
    protected ?Closure $resolveScopeUsing = null;

    /** @var (Closure(list<string>): array<string, string>)|null */
    protected ?Closure $resolveScopeLabelsUsing = null;

    public function __construct(
        protected string $connection,
        protected string $cacheStore,
        protected bool $enabled = true,
    ) {}

    public function connection(): Connection
    {
        return DB::connection($this->connection);
    }

    public function cache(): CacheRepository
    {
        return Cache::store($this->cacheStore);
    }

    /**
     * `$callback`'s result, shared through the cache for `$seconds`, run live while the cache is down.
     *
     * @internal
     *
     * @template T of array
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $key, int $seconds, Closure $callback): array
    {
        try {
            $value = $this->cache()->get($key);
        } catch (Throwable) {
            $value = null;
        }

        if (is_array($value)) {
            /** @var T $value */
            return $value;
        }

        $value = $callback();

        try {
            $this->cache()->put($key, $value, $seconds);
        } catch (Throwable) {
        }

        return $value;
    }

    /**
     * The database connection of the Spyglass tables.
     */
    public function connectionName(): string
    {
        return $this->connection;
    }

    public function cacheStore(): string
    {
        return $this->cacheStore;
    }

    /**
     * False while the storage is known not to answer: during a health check run after its database check failed or
     * was not run, or after a flush lost the connection. Check it before reading the Spyglass tables in a health check.
     */
    public function storageAvailable(): bool
    {
        return ! $this->unavailable;
    }

    /**
     * @internal
     */
    public function setStorageAvailable(bool $available): void
    {
        $this->unavailable = ! $available;
    }

    /**
     * @param  Closure(Request): bool  $callback
     */
    public function auth(Closure $callback): static
    {
        $this->authUsing = $callback;

        return $this;
    }

    public function check(Request $request): bool
    {
        return $this->authUsing
            ? (bool) ($this->authUsing)($request)
            : Gate::check('viewSpyglass', [$request->user()]);
    }

    /**
     * @param  (Closure(array<string, mixed>): ?string)|null  $callback
     */
    public function resolveScopeUsing(?Closure $callback): static
    {
        $this->resolveScopeUsing = $callback;

        return $this;
    }

    /**
     * @param  (Closure(list<string>): array<string, string>)|null  $callback
     */
    public function resolveScopeLabelsUsing(?Closure $callback): static
    {
        $this->resolveScopeLabelsUsing = $callback;

        return $this;
    }

    /**
     * Rows as arrays, with the label of their scope as `scope_label`.
     *
     * @param  iterable<object|array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public function withScopeLabels(iterable $rows): array
    {
        $rows = array_map(fn ($row) => (array) $row, is_array($rows) ? array_values($rows) : iterator_to_array($rows, false));
        $scopes = array_values(array_unique(array_filter(array_column($rows, 'scope'), 'is_string')));
        $labels = $scopes === [] ? [] : $this->scopeLabels($scopes);

        foreach ($rows as &$row) {
            if (array_key_exists('scope', $row)) {
                $row['scope_label'] = is_string($row['scope']) ? $labels[$row['scope']] : null;
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, string> scope => label
     */
    public function scopeLabels(array $scopes): array
    {
        $labels = $this->resolveScopeLabelsUsing ? ($this->resolveScopeLabelsUsing)($scopes) : [];

        return array_map(fn (string $scope) => $labels[$scope] ?? $scope, array_combine($scopes, $scopes));
    }

    /**
     * Snapshot of the whitelisted Context, or of the given values, and the scope derived from it, as `scope` and `context` columns.
     *
     * @param  array<string, mixed>|null  $context
     * @return array{scope: ?string, context: ?string}
     */
    public function captureContext(?array $context = null): array
    {
        return $this->ignore(function () use ($context) {
            try {
                $keys = config('spyglass.context', []);
                $context ??= $keys === [] ? [] : Context::only($keys);

                $scope = $this->resolveScopeUsing ? ($this->resolveScopeUsing)($context) : null;

                $scope = $scope === null ? null : Text::clip($scope, 191);

                return [
                    'scope' => $scope === '' ? null : $scope,
                    'context' => $context === [] ? null : (json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: null),
                ];
            } catch (Throwable $e) {
                $this->report('Spyglass failed to capture the context', $e);

                return ['scope' => null, 'context' => null];
            }
        });
    }

    /**
     * Buffer a row, adding `scope` and `context` captured now unless the row already has a `scope`.
     *
     * @param  array<string, mixed>  $row
     */
    public function insert(string $table, array $row): void
    {
        if (! $this->enabled || $this->ignoring) {
            return;
        }

        if (! array_key_exists('scope', $row)) {
            $row += $this->captureContext();
        }

        $this->inserts[$table][] = $row;
        $this->trackBufferSize();
    }

    /**
     * Buffer an upsert on the unique `$key` columns. Calls with the same key are merged in memory
     * (last `$values` win, `$increment` is summed, `$max` keeps the greatest, `$min` the smallest) and stored in one
     * batch per table. No context is captured: merge `captureContext()` into `$values` if needed.
     *
     * @param  non-empty-array<non-empty-string, mixed>  $key
     * @param  array<string, mixed>  $values
     * @param  array<string, int|float>  $increment
     * @param  array<string, mixed>  $max
     * @param  array<string, mixed>  $min
     */
    public function upsert(string $table, array $key, array $values = [], array $increment = [], array $max = [], array $min = []): void
    {
        if (! $this->enabled || $this->ignoring) {
            return;
        }

        ksort($key);
        // 1, '1' and true are the same row in the database, and one batch must not touch a row twice.
        $id = serialize(array_map(fn ($value) => is_scalar($value) ? (string) (is_bool($value) ? (int) $value : $value) : $value, $key));

        if (! isset($this->upserts[$table][$id])) {
            $this->upserts[$table][$id] = ['key' => $key, 'values' => $values, 'increment' => $increment, 'max' => $max, 'min' => $min];
            $this->trackBufferSize();

            return;
        }

        $pending = &$this->upserts[$table][$id];
        $pending['values'] = $values + $pending['values'];

        foreach ($increment as $column => $amount) {
            $pending['increment'][$column] = ($pending['increment'][$column] ?? 0) + $amount;
        }

        // A NULL never replaces a value: PHP's min() would pick it.
        foreach ($max as $column => $value) {
            $current = $pending['max'][$column] ?? null;
            $pending['max'][$column] = $current === null || $value === null ? $value ?? $current : max($current, $value);
        }

        foreach ($min as $column => $value) {
            $current = $pending['min'][$column] ?? null;
            $pending['min'][$column] = $current === null || $value === null ? $value ?? $current : min($current, $value);
        }
    }

    /**
     * Write and clear the buffer. Storage errors are logged at most once a minute and never thrown.
     */
    public function flush(): void
    {
        if ($this->inserts === [] && $this->upserts === []) {
            return;
        }

        [$inserts, $upserts] = [$this->inserts, $this->upserts];
        $this->inserts = $this->upserts = [];
        $this->buffered = 0;

        $this->unavailable = false;

        $this->ignore(function () use ($inserts, $upserts) {
            try {
                $db = $this->connection();
                // Connect once, so an unreachable server costs one timeout per flush instead of one per table.
                $db->getPdo();
            } catch (Throwable $e) {
                $this->report('Spyglass failed to store entries', $e);

                return;
            }

            foreach ($inserts as $table => $rows) {
                $this->storeInserts($db, $table, $rows);
            }

            foreach ($upserts as $table => $pending) {
                $this->storeUpserts($db, $table, $pending);
            }
        });
    }

    /**
     * Run the callback without recording, so storage and logging done by Spyglass itself never feed back into it.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function ignore(Closure $callback): mixed
    {
        $previous = $this->ignoring;
        $this->ignoring = true;

        try {
            return $callback();
        } finally {
            $this->ignoring = $previous;
        }
    }

    public function isIgnoring(): bool
    {
        return $this->ignoring;
    }

    /**
     * Add a custom module, from the `register()` of a service provider. The defaults go under its entry in
     * `spyglass.modules`, where the application's own options win, `enabled` included. A module the application does
     * not configure comes after the others. Registered once Spyglass has booted, the module has no routes or listeners:
     * a warning is logged.
     *
     * @experimental
     *
     * @param  class-string<Module>  $class
     * @param  array<string, mixed>  $defaults
     *
     * @throws InvalidArgumentException when its name is not a valid kind, is reserved or is taken by another module
     */
    public static function module(string $class, array $defaults = []): void
    {
        $name = $class::name();

        // The name is a URL segment and the kind of the module's entries in a 16-character column, where `:` starts
        // a suffix. The reserved names are the shipped kinds and the routes outside the modules.
        if (! preg_match('/^[a-z][a-z0-9_-]{0,15}\z/', $name) || in_array($name, ['exception', 'log', 'heartbeat', 'overview', 'modules', 'monitoring'], true)) {
            throw new InvalidArgumentException("Spyglass module [{$class}] cannot be named [{$name}]: use up to 16 lowercase letters, digits, `-` and `_`, starting with a letter, other than exception, log, heartbeat, overview, modules and monitoring.");
        }

        // Before Spyglass registers, on a config that was not published: merging the package config keeps an
        // existing `modules` list whole, so the list starts from the package's.
        if (! config()->has('spyglass.modules')) {
            config()->set('spyglass.modules', (require __DIR__.'/../config/spyglass.php')['modules']);
        }

        foreach (static::allModuleClasses() as $other) {
            if ($other !== $class && $other::name() === $name) {
                throw new InvalidArgumentException("Spyglass modules [{$other}] and [{$class}] share the name [{$name}].");
            }
        }

        $key = 'spyglass.modules.'.$class;
        config()->set($key, static::mergeOptions(['enabled' => true, ...$defaults], config($key, [])));

        // Not thrown: a deferred provider is loaded whenever its service is first needed, during any command.
        if (app()->bound(self::BOOTED)) {
            Log::warning("Spyglass module [{$class}] was registered after Spyglass booted, so it has no routes or listeners: register it from the register() method of a service provider that is not deferred.");
        }
    }

    /**
     * Options over defaults, key by key. A list or a scalar replaces the default whole.
     *
     * @param  array<array-key, mixed>  $defaults
     * @param  array<array-key, mixed>  $options
     * @return array<array-key, mixed>
     */
    protected static function mergeOptions(array $defaults, array $options): array
    {
        foreach ($options as $key => $value) {
            $default = $defaults[$key] ?? null;
            $defaults[$key] = is_array($value) && ! array_is_list($value) && is_array($default) && ! array_is_list($default)
                ? static::mergeOptions($default, $value)
                : $value;
        }

        return $defaults;
    }

    /**
     * The configured and the package module classes that are installed, enabled or not.
     *
     * @internal
     *
     * @return list<class-string<Module>>
     */
    public static function allModuleClasses(): array
    {
        return array_values(array_filter(
            array_unique([...array_keys(config('spyglass.modules', [])), ...array_keys((require __DIR__.'/../config/spyglass.php')['modules'])]),
            fn (int|string $class) => is_string($class) && is_subclass_of($class, Module::class),
        ));
    }

    /**
     * Enabled module classes keyed by name, in config order.
     *
     * @internal
     *
     * @return array<string, class-string<Module>>
     */
    public function moduleClasses(): array
    {
        $classes = [];

        foreach (config('spyglass.modules', []) as $class => $options) {
            if (! ($options['enabled'] ?? false)) {
                continue;
            }

            $name = $class::name();

            if (isset($classes[$name])) {
                throw new InvalidArgumentException("Spyglass modules [{$classes[$name]}] and [{$class}] share the name [{$name}].");
            }

            $classes[$name] = $class;
        }

        return $classes;
    }

    /**
     * Whether the module with this name is enabled. Read at call time: cached routes and long-running
     * processes outlive config changes.
     */
    public function enabled(string $module): bool
    {
        return isset($this->moduleClasses()[$module]);
    }

    /**
     * A datetime as stored: UTC, to the second.
     */
    public static function utc(CarbonInterface $time): string
    {
        return $time->copy()->utc()->toDateTimeString();
    }

    /**
     * A datetime as stored in the columns with milliseconds: UTC, as `Y-m-d H:i:s.v`.
     */
    public static function stamp(CarbonInterface $time): string
    {
        return $time->copy()->utc()->format('Y-m-d H:i:s.v');
    }

    /**
     * Enabled modules keyed by name.
     *
     * @internal
     *
     * @return array<string, Module>
     */
    public function modules(): array
    {
        return array_map(fn (string $class) => app($class), $this->moduleClasses());
    }

    /**
     * Bounds memory in long-running processes that never end a lifecycle, such as `schedule:work` or daemons.
     */
    protected function trackBufferSize(): void
    {
        if (++$this->buffered > 1000) {
            $this->flush();
        }
    }

    /**
     * Log an internal failure at most once a minute per process, so a storage outage does not flood the log.
     * The timestamp stays in memory because the cache may be down too.
     *
     * @internal
     */
    public function report(string $message, Throwable $e): void
    {
        $now = now()->getTimestamp();

        if ($this->reportedAt !== null && $now - $this->reportedAt < 60) {
            return;
        }

        $this->reportedAt = $now;

        $this->ignore(function () use ($message, $e) {
            try {
                Log::error($message.': '.$e->getMessage(), ['exception' => $e]);
            } catch (Throwable) {
            }
        });
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    protected function storeInserts(Connection $db, string $table, array $rows): void
    {
        foreach ($this->groupByColumns($rows) as $group) {
            foreach (array_chunk($group, $this->chunkSize($group[0])) as $chunk) {
                $this->storeRows($table, $chunk, fn (array $rows) => $db->table($table)->insert($rows));
            }
        }
    }

    /**
     * @param  array<string, array{key: non-empty-array<non-empty-string, mixed>, values: array<string, mixed>, increment: array<string, int|float>, max: array<string, mixed>, min: array<string, mixed>}>  $pending
     */
    protected function storeUpserts(Connection $db, string $table, array $pending): void
    {
        // The same order in every process, so concurrent batches lock rows in the same sequence.
        ksort($pending, SORT_STRING);

        $groups = [];

        foreach ($pending as $entry) {
            $signature = array_map(function (array $columns) {
                ksort($columns);

                return array_keys($columns);
            }, $entry);

            $groups[serialize($signature)][] = $entry;
        }

        foreach ($groups as $group) {
            $this->storeChunk($table, fn () => $this->storeUpsertGroup($db, $table, $group));
        }
    }

    /**
     * @param  non-empty-list<array{key: non-empty-array<non-empty-string, mixed>, values: array<string, mixed>, increment: array<string, int|float>, max: array<string, mixed>, min: array<string, mixed>}>  $group
     */
    protected function storeUpsertGroup(Connection $db, string $table, array $group): void
    {
        $first = $group[0];
        $update = array_keys($first['values']);

        foreach (array_keys($first['increment']) as $column) {
            $update[$column] = $this->upsertExpression($db, $table, $column, 'increment');
        }

        foreach (array_keys($first['max']) as $column) {
            $update[$column] = $this->upsertExpression($db, $table, $column, 'max');
        }

        foreach (array_keys($first['min']) as $column) {
            $update[$column] = $this->upsertExpression($db, $table, $column, 'min');
        }

        $rows = array_map(fn (array $entry) => $entry['key'] + $entry['values'] + $entry['increment'] + $entry['max'] + $entry['min'], $group);

        foreach (array_chunk($rows, $this->chunkSize($rows[0])) as $chunk) {
            $this->storeRows($table, $chunk, fn (array $rows) => $db->table($table)->upsert($rows, array_keys($first['key']), $update));
        }
    }

    /**
     * A rejected row, such as a value too long for its column, fails its whole statement: retried one by one,
     * it loses only itself.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Closure(list<array<string, mixed>>): mixed  $store
     */
    protected function storeRows(string $table, array $rows, Closure $store): void
    {
        if ($this->storeChunk($table, fn () => $store($rows)) || $this->unavailable || count($rows) === 1) {
            return;
        }

        foreach ($rows as $row) {
            $this->storeChunk($table, fn () => $store([$row]));
        }
    }

    /**
     * One failed statement must not stop the others, of this table or another one.
     */
    protected function storeChunk(string $table, Closure $store): bool
    {
        if ($this->unavailable) {
            return false;
        }

        try {
            $store();

            return true;
        } catch (Throwable $e) {
            $this->unavailable = $this->causedByLostConnection($e) || $this->causedByConcurrencyError($e);
            $this->report("Spyglass failed to store entries in [{$table}]", $e);

            return false;
        }
    }

    /**
     * SQLite before 3.32 allows at most 999 bound parameters per statement.
     *
     * @param  array<string, mixed>  $row
     * @return positive-int
     */
    public function chunkSize(array $row): int
    {
        return max(1, intdiv(999, count($row)));
    }

    /**
     * Batch statements need identical columns on every row.
     *
     * @param  array<array-key, array<string, mixed>>  $rows
     * @return list<list<array<string, mixed>>>
     */
    protected function groupByColumns(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            ksort($row);
            $groups[implode(',', array_keys($row))][] = $row;
        }

        return array_values($groups);
    }

    /**
     * @param  'increment'|'max'|'min'  $operation
     */
    protected function upsertExpression(Connection $db, string $table, string $column, string $operation): ExpressionContract
    {
        $grammar = $db->getQueryGrammar();
        $current = $grammar->wrap($column);

        $existing = $grammar->wrapTable($table).'.'.$current;
        $incoming = match ($db->getDriverName()) {
            'mysql', 'mariadb' => $db->getConfig('use_upsert_alias')
                ? $grammar->wrap('laravel_upsert_alias').'.'.$current
                : "values({$current})",
            'pgsql', 'sqlite' => 'excluded.'.$current,
            default => throw new RuntimeException("Spyglass does not support the [{$db->getDriverName()}] database driver."),
        };

        // Either side can be NULL: the existing value when the row was created by an upsert that did not set this
        // column, the incoming one when the caller had none. MySQL and SQLite return NULL if any argument is NULL.
        $either = "coalesce({$existing}, {$incoming}), coalesce({$incoming}, {$existing})";

        // @phpstan-ignore argument.type (built from wrapped column names declared by modules, never from input)
        return new Expression(match ($operation) {
            'increment' => "coalesce({$existing}, 0) + {$incoming}",
            'max' => ($db->getDriverName() === 'sqlite' ? 'max' : 'greatest')."({$either})",
            'min' => ($db->getDriverName() === 'sqlite' ? 'min' : 'least')."({$either})",
        });
    }
}
