<?php

namespace Keepsuit\Spyglass\Storage;

use Closure;
use Illuminate\Contracts\Database\Query\Expression as ExpressionContract;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Keepsuit\Spyglass\Support\Buckets;
use RuntimeException;
use Throwable;

/**
 * @internal
 */
class Buffer
{
    use DetectsConcurrencyErrors, DetectsLostConnections;

    /** Seconds the counters of a worker can wait in memory. */
    public const int COUNTERS_DELAY = 5;

    /** Seconds without storing after a failed connection. */
    protected const int STORE_RETRY_DELAY = 5;

    /** @var array<string, list<array<string, mixed>>> */
    protected array $inserts = [];

    /** @var array<string, array<string, array{key: non-empty-array<non-empty-string, mixed>, values: array<string, mixed>, increment: array<string, int|float>, max: array<string, mixed>, min: array<string, mixed>}>> */
    protected array $upserts = [];

    protected int $buffered = 0;

    /** Timestamp of the first entry in the buffer. */
    protected int $bufferedSince = 0;

    /** Process that recorded the entries in the buffer: a fork inherits them, and its parent stores them. */
    protected int|false $bufferedBy = false;

    protected bool $ignoring = false;

    /** Set when the storage stops answering, so the rest of the flush does not wait on it statement by statement. */
    protected bool $unavailable = false;

    protected ?int $reportedAt = null;

    /** Nothing is stored right after it, so a worker does not wait for a connect timeout on every job of an outage. */
    protected ?int $connectionFailedAt = null;

    public function __construct(
        protected string $connection,
        protected bool $enabled = true,
    ) {}

    /**
     * False after a flush lost the connection, or while a health check says the storage does not answer.
     */
    public function storageAvailable(): bool
    {
        return ! $this->unavailable;
    }

    public function setStorageAvailable(bool $available): void
    {
        $this->unavailable = ! $available;
    }

    public function accepting(): bool
    {
        return $this->enabled && ! $this->ignoring;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function insert(string $table, array $row): void
    {
        if (! $this->accepting()) {
            return;
        }

        $this->discardInherited();
        $this->inserts[$table][] = $row;
        $this->trackBufferSize();
    }

    /**
     * Calls with the same key are merged in memory: last `$values` win, `$increment` is summed, `$max` keeps the
     * greatest, `$min` the smallest.
     *
     * @param  non-empty-array<non-empty-string, mixed>  $key
     * @param  array<string, mixed>  $values
     * @param  array<string, int|float>  $increment
     * @param  array<string, mixed>  $max
     * @param  array<string, mixed>  $min
     */
    public function upsert(string $table, array $key, array $values = [], array $increment = [], array $max = [], array $min = []): void
    {
        if (! $this->accepting()) {
            return;
        }

        $this->discardInherited();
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
     * Storage errors are logged at most once a minute and never thrown.
     */
    public function flush(): void
    {
        $this->discardInherited();

        if ($this->inserts === [] && $this->upserts === []) {
            return;
        }

        [$inserts, $upserts] = [$this->inserts, $this->upserts];
        $this->clear();

        // Absolute, here and for the counters: a clock set back must not stretch the delay.
        if ($this->connectionFailedAt !== null && abs(now()->getTimestamp() - $this->connectionFailedAt) < static::STORE_RETRY_DELAY) {
            return;
        }

        $this->unavailable = false;

        $this->ignore(function () use ($inserts, $upserts) {
            try {
                $db = DB::connection($this->connection);
                // Connect once, so an unreachable server costs one timeout per flush instead of one per table.
                $db->getPdo();
                $this->connectionFailedAt = null;
            } catch (Throwable $e) {
                $this->connectionFailedAt = now()->getTimestamp();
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
     * Between the jobs of a worker: a write for each job costs more than a short job itself, and the workers of a
     * job class wait for each other on its counter row.
     */
    public function flushUnlessOnlyRecentCounters(): void
    {
        if (array_keys($this->upserts) === [Buckets::TABLE] && $this->inserts === [] && abs(now()->getTimestamp() - $this->bufferedSince) < static::COUNTERS_DELAY) {
            return;
        }

        $this->flush();
    }

    /**
     * So storage and logging done by Spyglass itself never feed back into it.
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
     * At most once a minute per process, so a storage outage does not flood the log. The timestamp stays in memory
     * because the cache may be down too.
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

    protected function discardInherited(): void
    {
        if ($this->buffered > 0 && $this->bufferedBy !== getmypid()) {
            $this->clear();
        }
    }

    protected function clear(): void
    {
        $this->inserts = $this->upserts = [];
        $this->buffered = 0;
    }

    /**
     * Bounds memory in long-running processes that never end a lifecycle, such as `schedule:work` or daemons.
     */
    protected function trackBufferSize(): void
    {
        if ($this->buffered === 0) {
            $this->bufferedSince = now()->getTimestamp();
            $this->bufferedBy = getmypid();
        }

        if (++$this->buffered > 1000) {
            $this->flush();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    protected function storeInserts(Connection $db, string $table, array $rows): void
    {
        foreach ($this->groupByColumns($rows) as $group) {
            foreach (array_chunk($group, self::chunkSize($group[0])) as $chunk) {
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

        foreach (array_chunk($rows, self::chunkSize($rows[0])) as $chunk) {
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
    public static function chunkSize(array $row): int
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
