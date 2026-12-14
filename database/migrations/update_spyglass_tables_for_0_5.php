<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Keepsuit\Spyglass\Facades\Spyglass;

/**
 * The 0.5 schema: `tag` in the shared tables, `data` in `spyglass_groups`, `spyglass_buckets` instead of
 * `spyglass_queue_aggregates`.
 *
 * Each statement commits on its own, so every step checks whether it already ran: a failed run can be run again.
 */
return new class extends Migration
{
    /** One transaction would lock the shared tables, and every request flushing into them, until the rewrite ends. */
    public $withinTransaction = false;

    protected const array COUNTERS = ['queued', 'processed', 'failed', 'released', 'timed_out'];

    public function getConnection(): ?string
    {
        return Spyglass::connection()->getName();
    }

    public function up(): void
    {
        // Recreated with its new name, as a fresh install names it.
        $this->dropIndex('spyglass_entries', ['kind', 'level', 'recorded_at']);
        $this->renameColumn('spyglass_entries', 'level', 'tag');

        if (! Schema::hasIndex('spyglass_entries', ['kind', 'tag', 'recorded_at'])) {
            // A short category to filter on: a log level, a status, or a custom kind's own.
            $this->alter('spyglass_entries', fn (Blueprint $table) => $table->string('tag', 64)->nullable()->change());
            $this->addIndex('spyglass_entries', ['kind', 'tag', 'recorded_at']);
        }

        if (Schema::hasColumn('spyglass_entries', 'cause_class')) {
            $this->rewrite('spyglass_entries', ['body', 'cause_class', 'cause_message'], fn ($query) => $query->where('kind', 'exception'), function (object $row) {
                $trace = json_decode((string) $row->body);

                // A body that is not a trace list was already moved, or cannot be read: left as it is.
                return is_array($trace) ? ['body' => json_encode([
                    'trace' => $trace,
                    'cause' => $row->cause_class === null ? null : ['class' => $row->cause_class, 'message' => (string) $row->cause_message],
                ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)] : null;
            });

            $this->alter('spyglass_entries', fn (Blueprint $table) => $table->dropColumn(['cause_class', 'cause_message']));
        }

        $this->dropIndex('spyglass_groups', ['kind', 'source_type', 'class', 'last_seen_at']);
        $this->renameColumn('spyglass_groups', 'class', 'tag');

        // Values shown but never filtered on, such as the location of an exception group.
        $this->addColumn('spyglass_groups', 'data', fn (Blueprint $table) => $table->json('data')->nullable());

        $this->addIndex('spyglass_groups', ['kind', 'source_type', 'tag', 'last_seen_at']);

        // The advisory details. Kept, not left to the next refresh: that would send a recovery and a new alert for each.
        $this->rewrite('spyglass_groups', ['source'], fn ($query) => $query->where('kind', 'health')->whereNotNull('source'), fn (object $row) => [
            // PostgreSQL's `json` rejects invalid text.
            'data' => json_validate((string) $row->source) ? $row->source : null,
            'source' => null,
        ]);

        if (Schema::hasColumn('spyglass_groups', 'file')) {
            $this->rewrite('spyglass_groups', ['file', 'line'], fn ($query) => $query->where('kind', 'exception')->whereNotNull('file'), fn (object $row) => [
                'data' => json_encode(['file' => $row->file, 'line' => $row->line === null ? null : (int) $row->line], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);

            $this->alter('spyglass_groups', fn (Blueprint $table) => $table->dropColumn(['file', 'line']));
        }

        if (! Schema::hasTable('spyglass_buckets')) {
            Schema::create('spyglass_buckets', function (Blueprint $table) {
                $table->id();
                // `{module}` or `{module}:{suffix}`.
                $table->string('kind', 16);
                // UTC. Each kind chooses its bucket size.
                $table->dateTime('bucket');
                // '' is the total of every scope. Empty instead of NULL: NULLs never match in a unique index.
                $table->string('scope', 191)->default('');
                $table->string('tag', 191)->default('');
                $table->string('subject', 255)->default('');
                $table->bigInteger('count')->default(0);
                $table->bigInteger('sum')->default(0);
                $table->bigInteger('max')->default(0);
            });
        }

        if (! Schema::hasIndex('spyglass_buckets', 'spyglass_buckets_key')) {
            // Lengths keep the key under MySQL's 3072-byte limit with utf8mb4. Not `group` or `key`: reserved in MySQL.
            $this->alter('spyglass_buckets', fn (Blueprint $table) => $table->unique(['kind', 'bucket', 'scope', 'tag', 'subject'], 'spyglass_buckets_key'));
        }

        $this->addIndex('spyglass_buckets', ['tag']);

        if (Schema::hasTable('spyglass_queue_aggregates')) {
            // Rows copied by a run that failed before the drop.
            DB::table('spyglass_buckets')->whereIn('kind', $this->kinds())->delete();

            $this->copyAggregates();

            Schema::drop('spyglass_queue_aggregates');
        }

        $this->alter('spyglass_queue_failed_jobs', function (Blueprint $table) {
            // Null for the jobs indexed from the failer: their exception object is gone.
            $table->string('exception_class', 255)->nullable()->change();
            $table->char('fingerprint', 40)->nullable()->change();
        });

        DB::table('spyglass_queue_failed_jobs')->where('exception_class', '')->update(['exception_class' => null]);
        DB::table('spyglass_queue_failed_jobs')->where('fingerprint', '')->update(['fingerprint' => null]);
    }

    public function down(): void
    {
        DB::table('spyglass_queue_failed_jobs')->whereNull('exception_class')->update(['exception_class' => '']);
        DB::table('spyglass_queue_failed_jobs')->whereNull('fingerprint')->update(['fingerprint' => '']);

        $this->alter('spyglass_queue_failed_jobs', function (Blueprint $table) {
            $table->string('exception_class', 255)->nullable(false)->change();
            $table->char('fingerprint', 40)->nullable(false)->change();
        });

        if (Schema::hasTable('spyglass_buckets')) {
            if (! Schema::hasTable('spyglass_queue_aggregates')) {
                Schema::create('spyglass_queue_aggregates', function (Blueprint $table) {
                    $table->id();
                    $table->dateTime('bucket');
                    $table->string('connection', 64);
                    $table->string('queue', 191);
                    $table->string('job', 255);
                    $table->string('scope', 191)->default('');
                    $table->unsignedInteger('queued')->default(0);
                    $table->unsignedInteger('processed')->default(0);
                    $table->unsignedInteger('failed')->default(0);
                    $table->unsignedInteger('released')->default(0);
                    $table->unsignedInteger('timed_out')->default(0);
                    $table->unsignedBigInteger('duration_sum')->default(0);
                    $table->unsignedInteger('duration_max')->default(0);
                });
            }

            if (! Schema::hasIndex('spyglass_queue_aggregates', 'spyglass_queue_aggregates_key')) {
                $this->alter('spyglass_queue_aggregates', fn (Blueprint $table) => $table->unique(['bucket', 'connection', 'queue', 'job', 'scope'], 'spyglass_queue_aggregates_key'));
            }

            $this->addIndex('spyglass_queue_aggregates', ['scope', 'bucket']);

            DB::table('spyglass_queue_aggregates')->delete();
            $this->restoreAggregates();

            Schema::drop('spyglass_buckets');
        }

        // MySQL adds each column in a statement of its own.
        $this->addColumn('spyglass_groups', 'file', fn (Blueprint $table) => $table->text('file')->nullable());
        $this->addColumn('spyglass_groups', 'line', fn (Blueprint $table) => $table->unsignedInteger('line')->nullable());

        if (Schema::hasColumn('spyglass_groups', 'data')) {
            $this->rewrite('spyglass_groups', ['data'], fn ($query) => $query->where('kind', 'exception')->whereNotNull('data'), function (object $row) {
                $data = (array) json_decode((string) $row->data, true);

                return ['file' => $data['file'] ?? null, 'line' => $data['line'] ?? null];
            });

            $this->rewrite('spyglass_groups', ['data'], fn ($query) => $query->where('kind', 'health')->whereNotNull('data'), fn (object $row) => [
                'source' => $row->data,
                'data' => null,
            ]);
        }

        $this->dropIndex('spyglass_groups', ['kind', 'source_type', 'tag', 'last_seen_at']);

        if (Schema::hasColumn('spyglass_groups', 'data')) {
            $this->alter('spyglass_groups', fn (Blueprint $table) => $table->dropColumn('data'));
        }

        $this->renameColumn('spyglass_groups', 'tag', 'class');
        $this->addIndex('spyglass_groups', ['kind', 'source_type', 'class', 'last_seen_at']);

        $this->addColumn('spyglass_entries', 'cause_class', fn (Blueprint $table) => $table->string('cause_class', 255)->nullable());
        $this->addColumn('spyglass_entries', 'cause_message', fn (Blueprint $table) => $table->text('cause_message')->nullable());

        $this->rewrite('spyglass_entries', ['body'], fn ($query) => $query->where('kind', 'exception'), function (object $row) {
            $body = json_decode((string) $row->body, true);

            return is_array($body) && array_key_exists('trace', $body) ? [
                'body' => json_encode($body['trace'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                'cause_class' => $body['cause']['class'] ?? null,
                'cause_message' => $body['cause']['message'] ?? null,
            ] : null;
        });

        $this->dropIndex('spyglass_entries', ['kind', 'tag', 'recorded_at']);
        $this->renameColumn('spyglass_entries', 'tag', 'level');

        if (! Schema::hasIndex('spyglass_entries', ['kind', 'level', 'recorded_at'])) {
            // Longer tags are valid in 0.5: strict MySQL and PostgreSQL refuse to narrow the column over them.
            DB::table('spyglass_entries')->whereRaw('length(level) > 16')->update(['level' => DB::raw('substr(level, 1, 16)')]);
            $this->alter('spyglass_entries', fn (Blueprint $table) => $table->string('level', 16)->nullable()->change());
            $this->addIndex('spyglass_entries', ['kind', 'level', 'recorded_at']);
        }
    }

    /**
     * @return list<string>
     */
    protected function kinds(): array
    {
        return array_map(fn (string $counter) => "queue:{$counter}", self::COUNTERS);
    }

    /**
     * @param  list<string>  $columns
     */
    protected function dropIndex(string $table, array $columns): void
    {
        if (Schema::hasIndex($table, $columns)) {
            $this->alter($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($columns));
        }
    }

    /**
     * @param  list<string>  $columns
     */
    protected function addIndex(string $table, array $columns): void
    {
        if (! Schema::hasIndex($table, $columns)) {
            $this->alter($table, fn (Blueprint $blueprint) => $blueprint->index($columns));
        }
    }

    /**
     * In a transaction where DDL is transactional, so that a step of several statements, such as SQLite's table
     * rebuild for `change()`, cannot stop halfway. MySQL commits each DDL statement: a transaction would fail there.
     */
    protected function alter(string $table, Closure $callback): void
    {
        $alter = fn () => Schema::table($table, $callback);

        in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? $alter() : DB::transaction($alter);
    }

    /**
     * @param  Closure(Blueprint): mixed  $column
     */
    protected function addColumn(string $table, string $name, Closure $column): void
    {
        if (! Schema::hasColumn($table, $name)) {
            $this->alter($table, $column);
        }
    }

    protected function renameColumn(string $table, string $from, string $to): void
    {
        if (Schema::hasColumn($table, $from)) {
            $this->alter($table, fn (Blueprint $blueprint) => $blueprint->renameColumn($from, $to));
        }
    }

    /**
     * Update the rows of `$table` matched by `$where` in chunks, each in a transaction, with what `$values` returns
     * for each of them; null leaves it as it is.
     *
     * @param  list<string>  $columns
     * @param  Closure(Builder): Builder  $where
     * @param  Closure(object): ?array<string, mixed>  $values
     */
    protected function rewrite(string $table, array $columns, Closure $where, Closure $values): void
    {
        // A lagging read replica would hide rows.
        $where(DB::table($table)->useWritePdo())->select(['id', ...$columns])->chunkById(500, fn ($rows) => DB::transaction(function () use ($table, $rows, $values) {
            foreach ($rows as $row) {
                if (($update = $values($row)) !== null) {
                    DB::table($table)->where('id', $row->id)->update($update);
                }
            }
        }));
    }

    /**
     * One row per counter. Old rows sum the durations of every outcome: they go on the row of the first outcome
     * counted, so totals, averages and maxima read the same. Grouped by the new key: two queues can clip to one tag.
     */
    protected function copyAggregates(): void
    {
        $grammar = DB::connection()->getQueryGrammar();
        [$connection, $queue] = [$grammar->wrap('connection'), $grammar->wrap('queue')];
        // As `Text::clip()` in the writer, in characters.
        $tag = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? "left(concat({$connection}, ':', {$queue}), 191)"
            : "substr({$connection} || ':' || {$queue}, 1, 191)";
        $before = [];

        foreach (self::COUNTERS as $counter) {
            $first = $counter === 'queued' ? '1 = 0' : implode(' and ', ['1 = 1', ...array_map(fn (string $previous) => "{$previous} = 0", $before)]);

            DB::table('spyglass_buckets')->insertUsing(
                ['kind', 'bucket', 'scope', 'tag', 'subject', 'count', 'sum', 'max'],
                DB::table('spyglass_queue_aggregates')
                    ->selectRaw("'queue:{$counter}', bucket, scope, {$tag}, job, sum({$counter}), "
                        ."sum(case when {$first} then duration_sum else 0 end), max(case when {$first} then duration_max else 0 end)")
                    ->where($counter, '>', 0)
                    ->groupByRaw("bucket, scope, {$tag}, job"),
            );

            if ($counter !== 'queued') {
                $before[] = $counter;
            }
        }
    }

    protected function restoreAggregates(): void
    {
        $grammar = DB::connection()->getQueryGrammar();
        [$count, $sum, $max] = [$grammar->wrap('count'), $grammar->wrap('sum'), $grammar->wrap('max')];
        [$connection, $queue] = match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => ["substring_index(tag, ':', 1)", "substr(tag, locate(':', tag) + 1)"],
            'pgsql' => ["split_part(tag, ':', 1)", "substr(tag, strpos(tag, ':') + 1)"],
            default => ["substr(tag, 1, instr(tag, ':') - 1)", "substr(tag, instr(tag, ':') + 1)"],
        };
        $counters = implode(', ', array_map(fn (string $counter) => "sum(case when kind = 'queue:{$counter}' then {$count} else 0 end)", self::COUNTERS));

        DB::table('spyglass_queue_aggregates')->insertUsing(
            ['bucket', 'connection', 'queue', 'job', 'scope', ...self::COUNTERS, 'duration_sum', 'duration_max'],
            DB::table('spyglass_buckets')
                ->selectRaw("bucket, {$connection}, {$queue}, subject, scope, {$counters}, sum({$sum}), max({$max})")
                ->whereIn('kind', $this->kinds())
                ->groupBy('bucket', 'scope', 'tag', 'subject'),
        );
    }
};
