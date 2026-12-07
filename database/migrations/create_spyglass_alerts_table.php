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
    }

    public function down(): void
    {
        Schema::dropIfExists('spyglass_alerts');
    }
};
