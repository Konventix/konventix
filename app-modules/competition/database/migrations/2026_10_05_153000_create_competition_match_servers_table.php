<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a match is played and how its server is doing (GameOps spec §9.4):
 * Competition's own read model of GameOps' session events, one row per
 * match. The server password is GameOps' to hand out (operator ruling
 * 2026-09-22) and is stored encrypted; the address and password are cleared
 * when the server goes away, the session state stays for the timeline.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competition_match_servers', function (Blueprint $table): void {
            // ULID primary key — ADR-0014.
            $table->ulid('id')->primary();

            // Brand-owned — ADR-0010.
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();

            // Inside this module: a real foreign key.
            $table->foreignUlid('match_id')->unique()->constrained('competition_matches')->cascadeOnDelete();

            $table->string('connect_host')->nullable();
            $table->integer('connect_port')->nullable();
            $table->integer('tv_port')->nullable();
            $table->text('server_password')->nullable();
            $table->string('session_state', 32)->nullable();
            $table->timestampTz('live_at')->nullable();

            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_match_servers');
    }
};
