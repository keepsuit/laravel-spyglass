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
        // Apart from `spyglass_alerts`, whose rows go once a key recovers or is no longer reported: a mute outlives them.
        Schema::create('spyglass_alert_mutes', function (Blueprint $table) {
            $table->id();
            // `{module}.{condition}`.
            $table->string('condition', 64);
            $table->char('key_hash', 40);
            $table->text('key');
            // The alert when muted: its row can go, and a key can be a hash.
            $table->text('subject');
            // Null: forever.
            $table->dateTime('until', 3)->nullable();
            $table->dateTime('created_at', 3);

            $table->unique(['condition', 'key_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spyglass_alert_mutes');
    }
};
