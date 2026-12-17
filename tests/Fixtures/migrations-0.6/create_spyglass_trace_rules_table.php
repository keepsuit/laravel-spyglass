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
        Schema::dropIfExists('spyglass_trace_rules');
    }
};
