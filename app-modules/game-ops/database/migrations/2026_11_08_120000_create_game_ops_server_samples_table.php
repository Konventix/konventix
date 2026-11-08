<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The status history (#760 slice 2, D-GOP-24): one sample per probed
     * server per minute. `target_type` is `static` (a catalogue server) or
     * `deployment` (a match server) and `target_id` its ULID, a plain id and
     * no foreign key, because a match server's row may go while its history
     * is kept for the event's recap; the 30-day prune is what ends a sample.
     * No player names, only counts. An outage is a run of `online = false`.
     */
    public function up(): void
    {
        Schema::create('game_ops_server_samples', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('target_type', 16);
            $table->ulid('target_id');
            $table->timestampTz('minute');
            $table->boolean('online');
            $table->unsignedSmallInteger('players')->nullable();
            $table->unsignedSmallInteger('max_players')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();

            $table->unique(['target_type', 'target_id', 'minute']);
            $table->index(['brand_id', 'minute']);
            $table->index('minute');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_server_samples');
    }
};
