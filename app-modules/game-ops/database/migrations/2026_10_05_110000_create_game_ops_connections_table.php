<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A brand's Spawnpoint and TMT2 connections (design §4.2, D-GOP-07,
 * ADR-0028): one row per brand and kind. `secrets` is `text` because it
 * holds ciphertext (`encrypted:array`), not JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_ops_connections', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('base_url', 2048);
            $table->text('secrets')->nullable();
            $table->timestampTz('last_tested_at')->nullable();
            $table->string('last_test_outcome', 32)->nullable();
            $table->timestampsTz();

            $table->unique(['brand_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_connections');
    }
};
