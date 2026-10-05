<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The discipline editor's game picker (ADR-0062, GameOps design §9.1):
 * Competition's own copy of GameOps' catalogue, projected from
 * `GameCatalogued` / `GameRetired`. `game_id` is GameOps' ULID — unique, no
 * foreign key (ADR-0014).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competition_game_catalogue', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('game_id')->unique();
            $table->string('name');
            $table->string('slug', 64);
            $table->ulid('icon_media_id')->nullable();
            $table->string('engine', 16);
            $table->json('modes');
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();

            $table->index(['brand_id', 'retired_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_game_catalogue');
    }
};
