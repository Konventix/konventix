<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calls to play (board design §8.5): when the desk asked a round (or a whole
 * block, `round` null) to play, for the 15-minute limit and the "last call"
 * display. `issued_by` is a personal reference; the GDPR handler exports and
 * nulls it (§9.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competition_play_calls', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('brand_id')->index();
            $table->foreignUlid('stage_id')->constrained('competition_stages')->cascadeOnDelete();
            $table->string('bracket', 32)->nullable();
            $table->unsignedSmallInteger('round')->nullable();
            $table->ulid('issued_by')->nullable();
            $table->timestampTz('issued_at');
            $table->timestamps();

            $table->index(['stage_id', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_play_calls');
    }
};
