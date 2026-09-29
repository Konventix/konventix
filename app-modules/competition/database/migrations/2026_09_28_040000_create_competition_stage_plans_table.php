<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The organizer's plan for one stage (board design §4.1): when it starts
 * (null follows the stage before, or the competition's start), how long a
 * round takes from "playable" to "last result" with the waiting included,
 * the reserve on top, and per-round overrides keyed `"<bracket>|<round>"`
 * (`RoundShape::keyFor()`). Everything the board shows beyond this and
 * `started_at` is computed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competition_stage_plans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('brand_id')->index();
            $table->foreignUlid('stage_id')->unique()->constrained('competition_stages')->cascadeOnDelete();
            $table->timestampTz('planned_starts_at')->nullable();
            $table->unsignedSmallInteger('turnaround_minutes');
            $table->unsignedSmallInteger('reserve_minutes');
            $table->unsignedSmallInteger('entrant_count_override')->nullable();
            $table->unsignedSmallInteger('leaderboard_minutes')->nullable();
            $table->boolean('calibrate')->default(true);
            $table->json('round_overrides');
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_stage_plans');
    }
};
