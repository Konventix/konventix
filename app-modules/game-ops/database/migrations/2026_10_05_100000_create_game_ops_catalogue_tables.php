<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GameOps' catalogue (design §4.1). `icon_media_id` is Platform's media item
 * by plain ULID (ADR-0014); `game_id` is this module's own table, so it is
 * a real foreign key. A mode's `key` is what Competition stores as a
 * discipline's `game_mode`, unique per game.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_ops_games', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug', 64);
            $table->ulid('icon_media_id')->nullable();
            $table->string('engine', 16);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['brand_id', 'slug']);
        });

        Schema::create('game_ops_game_modes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('game_id')->constrained('game_ops_games')->cascadeOnDelete();
            $table->string('key', 64);
            $table->string('name');
            $table->smallInteger('team_size')->default(5);
            $table->string('spawnpoint_template', 63);
            $table->integer('ttl_seconds')->default(7200);
            $table->smallInteger('lead_minutes')->default(10);
            $table->smallInteger('sort_order')->default(0);
            $table->timestampsTz();

            $table->unique(['game_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_game_modes');
        Schema::dropIfExists('game_ops_games');
    }
};
