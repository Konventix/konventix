<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Community's read model of "this event exists on this brand, and ended at
 * this instant" (ADR-0004), fed by Event's contract events through
 * `Listeners\ProjectEventSummary`. An event room is only created for an event
 * listed here (final review C1, 0.21.0) and is born closed when the event
 * already ended (I1): `closed_at` is the instant `EventConcluded` or
 * `EventCancelled` carried — the same one `CloseRoomOnEventClosed` stamps.
 *
 * Unique per `(brand_id, event_id)`. `event_id` is a plain ULID (ADR-0014).
 *
 * **Backfill.** Events that exist before this migration are copied from the
 * `events` table, read-only and in one pass, so no shoutbox goes dark during
 * the rollout; `event:replay-details --with-state` rebuilds the same rows
 * from the contract and is idempotent against them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_event_summaries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id')->index();
            $table->timestampTz('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'event_id']);
        });

        if (! Schema::hasTable('events')) {
            return;
        }

        DB::table('events')->orderBy('id')->chunk(500, function ($events): void {
            DB::table('community_event_summaries')->insert($events->map(fn (object $event): array => [
                'id' => (string) Str::ulid(),
                'brand_id' => $event->brand_id,
                'event_id' => $event->id,
                'closed_at' => $event->concluded_at ?? $event->cancelled_at,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_event_summaries');
    }
};
