<?php

namespace Keepsuit\Spyglass;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Keepsuit\Spyglass\Modules\Module;
use Keepsuit\Spyglass\Modules\Modules;
use Keepsuit\Spyglass\Modules\Notifications\Send;
use Keepsuit\Spyglass\Storage\Buffer;
use Keepsuit\Spyglass\Support\Text;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class Spyglass
{
    /**
     * Container key bound once Spyglass has booted its modules and registered their routes.
     *
     * @internal
     */
    public const string BOOTED = 'spyglass.booted';

    protected Buffer $buffer;

    /** @var (Closure(Request): bool)|null */
    protected ?Closure $authUsing = null;

    /** @var (Closure(array<string, mixed>): ?string)|null */
    protected ?Closure $resolveScopeUsing = null;

    /** @var (Closure(Request): bool)|null */
    protected ?Closure $traceWhen = null;

    /** @var (Closure(Request, Response): bool)|null */
    protected ?Closure $keepTraceWhen = null;

    /** @var (Closure(list<string>): array<string, string>)|null */
    protected ?Closure $resolveScopeLabelsUsing = null;

    /** @var (Closure(Send): bool)|null */
    protected ?Closure $recordSendWhen = null;

    public function __construct(
        protected string $connection,
        protected string $cacheStore,
        bool $enabled = true,
        ?Buffer $buffer = null,
    ) {
        $this->buffer = $buffer ?? new Buffer($connection, $enabled);
    }

    public function connection(): Connection
    {
        return DB::connection($this->connection);
    }

    /**
     * @internal
     */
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

    /**
     * @internal
     */
    public function cacheStore(): string
    {
        return $this->cacheStore;
    }

    /**
     * False while the storage is known not to answer: during a health check run after its database check failed or
     * was not run, or after a flush lost the connection. Check it before reading the Spyglass tables in a health check.
     *
     * @experimental
     */
    public function storageAvailable(): bool
    {
        return $this->buffer->storageAvailable();
    }

    /**
     * @internal
     */
    public function setStorageAvailable(bool $available): void
    {
        $this->buffer->setStorageAvailable($available);
    }

    /**
     * @param  Closure(Request): bool  $callback
     */
    public function auth(Closure $callback): static
    {
        $this->authUsing = $callback;

        return $this;
    }

    /**
     * @internal
     */
    public function check(Request $request): bool
    {
        return $this->authUsing
            ? (bool) ($this->authUsing)($request)
            : Gate::check('viewSpyglass', [$request->user()]);
    }

    /**
     * Trace the requests the callback accepts, on top of the trace rules, once routed. Needs the request traces module.
     *
     * @param  (Closure(Request): bool)|null  $callback
     */
    public function traceWhen(?Closure $callback): static
    {
        $this->traceWhen = $callback;

        return $this;
    }

    /**
     * Keep only the request traces the callback accepts, once the response is sent: slow requests, errors.
     *
     * @param  (Closure(Request, Response): bool)|null  $callback
     */
    public function keepTraceWhen(?Closure $callback): static
    {
        $this->keepTraceWhen = $callback;

        return $this;
    }

    /**
     * @internal
     */
    public function shouldTrace(Request $request): bool
    {
        return $this->traceWhen !== null && (bool) ($this->traceWhen)($request);
    }

    /**
     * @internal
     */
    public function shouldKeepTrace(Request $request, Response $response): bool
    {
        return $this->keepTraceWhen === null || (bool) ($this->keepTraceWhen)($request, $response);
    }

    /**
     * Record only the mail and notification sends the callback accepts; the others are neither stored nor counted.
     * Needs the notifications module.
     *
     * @param  (Closure(Send): bool)|null  $callback
     */
    public function recordSendWhen(?Closure $callback): static
    {
        $this->recordSendWhen = $callback;

        return $this;
    }

    /**
     * @internal
     */
    public function shouldRecordSend(Send $send): bool
    {
        return $this->recordSendWhen === null || (bool) ($this->recordSendWhen)($send);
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
     * @internal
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
     * @internal
     *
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
     * @experimental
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
     * @experimental
     *
     * @param  array<string, mixed>  $row
     */
    public function insert(string $table, array $row): void
    {
        if ($this->buffer->accepting() && ! array_key_exists('scope', $row)) {
            $row += $this->captureContext();
        }

        $this->buffer->insert($table, $row);
    }

    /**
     * Buffer an upsert on the unique `$key` columns. Calls with the same key are merged in memory
     * (last `$values` win, `$increment` is summed, `$max` keeps the greatest, `$min` the smallest) and stored in one
     * batch per table. No context is captured: merge `captureContext()` into `$values` if needed.
     *
     * @experimental
     *
     * @param  non-empty-array<non-empty-string, mixed>  $key
     * @param  array<string, mixed>  $values
     * @param  array<string, int|float>  $increment
     * @param  array<string, mixed>  $max
     * @param  array<string, mixed>  $min
     */
    public function upsert(string $table, array $key, array $values = [], array $increment = [], array $max = [], array $min = []): void
    {
        $this->buffer->upsert($table, $key, $values, $increment, $max, $min);
    }

    /**
     * Write and clear the buffer. Storage errors are logged at most once a minute and never thrown.
     */
    public function flush(): void
    {
        $this->buffer->flush();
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
        return $this->buffer->ignore($callback);
    }

    /**
     * @internal
     */
    public function isIgnoring(): bool
    {
        return $this->buffer->isIgnoring();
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
        Modules::register($class, $defaults);
    }

    /**
     * Whether the module with this name is enabled. Read at call time: cached routes and long-running
     * processes outlive config changes.
     */
    public function enabled(string $module): bool
    {
        return app(Modules::class)->isEnabled($module);
    }

    /**
     * A datetime to the second, in UTC as `Y-m-d H:i:s`: for the datetime columns of a module's own tables that have
     * second precision. Use `stamp()` for the shared tables.
     *
     * @experimental
     */
    public static function utc(CarbonInterface $time): string
    {
        return $time->copy()->utc()->toDateTimeString();
    }

    /**
     * A datetime with milliseconds, in UTC as `Y-m-d H:i:s.v`: required by the shared tables, whose datetime columns
     * have millisecond precision. On SQLite, a value to the second compares as earlier than the same second with
     * milliseconds.
     *
     * @experimental
     */
    public static function stamp(CarbonInterface $time): string
    {
        return $time->copy()->utc()->format('Y-m-d H:i:s.v');
    }

    /**
     * Log an internal failure at most once a minute per process, so a storage outage does not flood the log.
     * The timestamp stays in memory because the cache may be down too.
     *
     * @internal
     */
    public function report(string $message, Throwable $e): void
    {
        $this->buffer->report($message, $e);
    }
}
