<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An event as GameOps knows it (#760, ADR-0004): the slug the player's server
 * page resolves `/events/{slug}/servers` by, the name it is headed with, the
 * lifecycle state and the start and end that decide which servers are worth
 * probing now. GameOps may not read Event's tables, so
 * `Listeners\ProjectEventSummary` fills it from Event's contract events, the
 * shape Agenda, Admission and Competition keep. `event:replay-details
 * --with-state` backfills it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_ops_event_summaries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id');
            $table->string('slug')->nullable();
            $table->string('name')->nullable();
            $table->string('state')->nullable();
            $table->string('timezone')->nullable();
            $table->string('starts_at', 19)->nullable();
            $table->string('ends_at', 19)->nullable();
            $table->timestampsTz();

            $table->unique(['brand_id', 'event_id']);
            $table->index(['brand_id', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_event_summaries');
    }
};
