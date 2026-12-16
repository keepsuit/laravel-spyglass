<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Keepsuit\Spyglass\Facades\Spyglass;

/**
 * From the 0.5 schema to 1.0: `fingerprint` instead of `signature` in the shared tables, the shipped kinds named
 * after their modules, and `ref` in `spyglass_entries`. Does nothing on a fresh 1.0 install.
 *
 * Each statement commits on its own, so every step checks whether it already ran: a failed run can be run again.
 */
return new class extends Migration
{
    /** One transaction would lock the shared tables, and every request flushing into them, until the rewrite ends. */
    public $withinTransaction = false;

    /** @var array<string, string> */
    protected const array KINDS = ['exception' => 'exceptions', 'log' => 'logs', 'request-trace' => 'request-traces'];

    /** @var array<string, string> */
    protected const array INDEXES = ['kind_signature_recorded_at' => 'kind_fingerprint_recorded_at', 'kind_scope_signature_recorded_at' => 'kind_scope_fingerprint_recorded_at'];

    public function getConnection(): ?string
    {
        return Spyglass::connection()->getName();
    }

    public function up(): void
    {
        if (Schema::hasColumn('spyglass_entries', 'level')) {
            throw new RuntimeException('Spyglass 1.0 upgrades the 0.5 tables only: install Spyglass 0.5 and run its migrations first.');
        }

        $this->rename('signature', 'fingerprint', self::INDEXES);
        $this->renameKinds(self::KINDS);

        if (! Schema::hasColumn('spyglass_entries', 'ref')) {
            $this->alter('spyglass_entries', fn (Blueprint $table) => $table->char('ref', 26)->nullable()->after('source_id'));
        }

        if (! Schema::hasIndex('spyglass_entries', ['ref'])) {
            $this->alter('spyglass_entries', fn (Blueprint $table) => $table->index('ref'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('spyglass_entries', ['ref'])) {
            $this->alter('spyglass_entries', fn (Blueprint $table) => $table->dropIndex(['ref']));
        }

        if (Schema::hasColumn('spyglass_entries', 'ref')) {
            $this->alter('spyglass_entries', fn (Blueprint $table) => $table->dropColumn('ref'));
        }

        /** @var array<string, string> $kinds */
        $kinds = array_flip(self::KINDS);
        /** @var array<string, string> $indexes */
        $indexes = array_flip(self::INDEXES);

        $this->renameKinds($kinds);
        $this->rename('fingerprint', 'signature', $indexes);
    }

    /**
     * @param  array<string, string>  $indexes
     */
    protected function rename(string $from, string $to, array $indexes): void
    {
        foreach (['spyglass_entries', 'spyglass_groups'] as $table) {
            if (Schema::hasColumn($table, $from)) {
                $this->alter($table, fn (Blueprint $blueprint) => $blueprint->renameColumn($from, $to));
            }
        }

        // As a fresh install names them.
        foreach ($indexes as $old => $new) {
            if (Schema::hasIndex('spyglass_entries', "spyglass_entries_{$old}_index")) {
                $this->alter('spyglass_entries', fn (Blueprint $blueprint) => $blueprint->renameIndex("spyglass_entries_{$old}_index", "spyglass_entries_{$new}_index"));
            }
        }
    }

    /**
     * @param  array<string, string>  $kinds
     */
    protected function renameKinds(array $kinds): void
    {
        // `down()` run again after it renamed the column back.
        $column = Schema::hasColumn('spyglass_groups', 'fingerprint') ? 'fingerprint' : 'signature';

        foreach ($kinds as $old => $new) {
            // A process already on the new code may have recorded a twin under the new kind meanwhile: the renamed row
            // replaces it, or the update would break the unique key on every run.
            DB::table('spyglass_groups')->useWritePdo()->where('kind', $old)->select(['id', "{$column} as fingerprint", 'source_type', 'source_hash'])
                ->chunkById(1000, fn ($rows) => DB::transaction(function () use ($rows, $new, $column) {
                    foreach ($rows as $row) {
                        DB::table('spyglass_groups')->where('kind', $new)->where($column, $row->fingerprint)
                            ->where('source_type', $row->source_type)->where('source_hash', $row->source_hash)->delete();
                    }

                    DB::table('spyglass_groups')->whereIn('id', $rows->pluck('id'))->update(['kind' => $new]);
                }));

            // In chunks: one update of every occurrence would lock the table, and every request flushing into it.
            DB::table('spyglass_entries')->useWritePdo()->where('kind', $old)->select('id')
                ->chunkById(1000, fn ($rows) => DB::table('spyglass_entries')->whereIn('id', $rows->pluck('id'))->update(['kind' => $new]));
        }
    }

    /**
     * In a transaction where DDL is transactional, so that a step of several statements, such as SQLite's table
     * rebuild, cannot stop halfway. MySQL commits each DDL statement: a transaction would fail there.
     */
    protected function alter(string $table, Closure $callback): void
    {
        $alter = fn () => Schema::table($table, $callback);

        in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? $alter() : DB::transaction($alter);
    }
};
