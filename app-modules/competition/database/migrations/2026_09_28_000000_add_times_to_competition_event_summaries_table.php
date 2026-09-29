<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The event's start and end on Competition's copy of it (board design §8.1,
 * ADR-0027): wall-clock strings exactly as `EventCreated`/`EventRescheduled`
 * carry them, read with the row's `timezone`. Strings rather than
 * `timestamp` so nothing ever converts them through the application's zone.
 * `event:replay-details` re-emits `EventRescheduled` and backfills them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_event_summaries', function (Blueprint $table): void {
            $table->string('starts_at', 19)->nullable()->after('timezone');
            $table->string('ends_at', 19)->nullable()->after('starts_at');
        });
    }

    public function down(): void
    {
        Schema::table('competition_event_summaries', function (Blueprint $table): void {
            $table->dropColumn(['starts_at', 'ends_at']);
        });
    }
};
