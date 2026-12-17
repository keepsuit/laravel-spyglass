<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Keepsuit\Spyglass\Facades\Spyglass;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Spyglass::connection()->getName();
    }

    public function up(): void
    {
        // Single entries, such as exception occurrences and log entries, often throttled: `spyglass_groups` keeps their
        // exact counts.
        Schema::create('spyglass_entries', function (Blueprint $table) {
            $table->id();
            // `{module}` or `{module}:{suffix}`.
            $table->string('kind', 16);
            // The group of the entry, such as an exception fingerprint or the digest of a log level and message.
            $table->char('fingerprint', 40);
            // A short category to filter on: a log level, a status, or a custom kind's own.
            $table->string('tag', 64)->nullable();
            $table->dateTime('recorded_at', 3);
            $table->text('message');
            // Not JSON: truncation can cut a log context short. Medium: an escaped trace can exceed MySQL's 64 KB TEXT.
            $table->mediumText('body')->nullable();
            $table->string('source_type', 16)->nullable();
            $table->text('source')->nullable();
            // The scheduled task run, the job uuid or the request trace.
            $table->string('source_id', 64)->nullable();
            // A ULID shared by entries recorded together, such as a failed call and the exception it raised.
            $table->char('ref', 26)->nullable();
            $table->string('route', 255)->nullable();
            $table->string('user_id', 191)->nullable();
            $table->string('scope', 191)->nullable();
            $table->json('context')->nullable();

            $table->index(['kind', 'recorded_at']);
            $table->index(['kind', 'fingerprint', 'recorded_at']);
            $table->index(['kind', 'tag', 'recorded_at']);
            $table->index(['kind', 'scope', 'recorded_at']);
            $table->index(['kind', 'scope', 'fingerprint', 'recorded_at']);
            $table->index(['source_type', 'source_id']);
            $table->index('ref');
        });

        // One total row per group (`source_type` ''), and one per source of a group.
        Schema::create('spyglass_groups', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->char('fingerprint', 40);
            $table->string('source_type', 16)->default('');
            // The key, as `source` can be longer than an index allows. '' on the total row.
            $table->char('source_hash', 40)->default('');
            $table->text('source')->nullable();
            $table->string('tag', 255)->nullable();
            $table->text('message')->nullable();
            // Values shown but never filtered on, such as the location of an exception group.
            $table->json('data')->nullable();
            $table->unsignedBigInteger('count')->default(0);
            $table->dateTime('first_seen_at', 3)->nullable();
            // Milliseconds: an occurrence in the same second as the resolution must still reopen the group.
            $table->dateTime('last_seen_at', 3);
            $table->dateTime('resolved_at', 3)->nullable();

            $table->unique(['kind', 'fingerprint', 'source_type', 'source_hash'], 'spyglass_groups_key');
            $table->index(['kind', 'source_type', 'last_seen_at']);
            $table->index(['kind', 'source_type', 'tag', 'last_seen_at']);
            $table->index(['kind', 'last_seen_at']);
        });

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

            // Lengths keep the key under MySQL's 3072-byte limit with utf8mb4. Not `group` or `key`: reserved in MySQL.
            $table->unique(['kind', 'bucket', 'scope', 'tag', 'subject'], 'spyglass_buckets_key');
            $table->index('tag');
        });

        Schema::create('spyglass_queue_failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid', 36)->unique();
            $table->string('connection', 64);
            $table->string('queue', 191);
            $table->string('job', 255);
            $table->unsignedInteger('attempts');
            // Null for the jobs indexed from the failer: their exception object is gone.
            $table->string('exception_class', 255)->nullable();
            $table->char('fingerprint', 40)->nullable();
            $table->string('scope', 191)->nullable();
            $table->json('context')->nullable();
            $table->dateTime('failed_at');

            $table->index('failed_at');
            $table->index(['scope', 'failed_at']);
            $table->index(['queue', 'failed_at']);
            $table->index(['job', 'failed_at']);
        });

        // Published by the scheduler on every tick, so the dashboard never has to boot Artisan.
        Schema::create('spyglass_schedule_tasks', function (Blueprint $table) {
            $table->char('key', 40)->primary();
            $table->string('label', 255);
            $table->string('type', 16);
            // Constructor arguments of a job.
            $table->string('detail', 255)->nullable();
            $table->text('command')->nullable();
            $table->text('description')->nullable();
            // One per time the task is registered at: {expression, timezone, repeat_seconds}.
            $table->json('schedules');
            $table->json('environments')->nullable();
            $table->boolean('without_overlapping')->default(false);
            $table->dateTime('first_seen_at', 3);
            $table->dateTime('last_seen_at', 3)->index();
            $table->dateTime('last_skipped_at', 3)->nullable();
            $table->string('last_skip_reason', 32)->nullable();
            // Successful runs of sub-minute tasks are not rows: only the last one, here.
            $table->dateTime('last_run_at', 3)->nullable();
            $table->unsignedInteger('last_duration_ms')->nullable();
        });

        Schema::create('spyglass_schedule_runs', function (Blueprint $table) {
            // Generated when the task starts, so every later write of the run is an upsert on it.
            $table->ulid('id')->primary();
            $table->char('task', 40);
            $table->dateTime('started_at', 3);
            $table->dateTime('finished_at', 3)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('status', 16);
            $table->integer('exit_code')->nullable();
            $table->text('output')->nullable();
            $table->string('exception_class', 255)->nullable();
            $table->char('fingerprint', 40)->nullable();
            // Size of an appended output file when the run started: its output is what follows.
            $table->unsignedBigInteger('output_offset')->nullable();
            $table->string('host', 191);
            $table->string('scope', 191)->nullable();
            $table->json('context')->nullable();

            $table->index(['task', 'started_at', 'id']);
            $table->index('started_at');
        });

        // One row per alert condition that is not ok, deleted once its recovery is sent. Not in the cache: a flush
        // would send every alert again.
        Schema::create('spyglass_alerts', function (Blueprint $table) {
            $table->id();
            // `{module}.{condition}`.
            $table->string('condition', 64);
            // The key, as a job class or a `connection:queue` can be longer than an index allows.
            $table->char('key_hash', 40);
            $table->text('key');
            // `pending` until confirmed, `failing`, `resolved` until every channel told of the failure is told of it.
            $table->string('status', 16);
            // The last alert, for the recovery once its source is gone.
            $table->json('alert');
            // When each channel was last told of the failure.
            $table->json('notified');
            // The last run whose condition reported the key: a key no longer reported is forgotten after a day.
            $table->dateTime('evaluated_at', 3);

            $table->unique(['condition', 'key_hash']);
        });

        // Which requests the request traces module traces, created from the dashboard.
        Schema::create('spyglass_trace_rules', function (Blueprint $table) {
            $table->id();
            // A route name, or a path or route URI starting with `/`; `*` matches any part.
            $table->string('pattern', 255);
            $table->string('user_id', 191)->nullable();
            $table->string('scope', 191)->nullable();
            $table->dateTime('expires_at', 3)->index();
            $table->unsignedInteger('max_traces');
            $table->unsignedInteger('traces_count')->default(0);
            $table->dateTime('created_at', 3);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spyglass_entries');
        Schema::dropIfExists('spyglass_groups');
        Schema::dropIfExists('spyglass_buckets');
        Schema::dropIfExists('spyglass_queue_failed_jobs');
        Schema::dropIfExists('spyglass_schedule_tasks');
        Schema::dropIfExists('spyglass_schedule_runs');
        Schema::dropIfExists('spyglass_alerts');
        Schema::dropIfExists('spyglass_trace_rules');
    }
};
