<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a contact list needs to say "met at SX31" and to prefer the event
     * that is running (#655, D-BDG-05): the event's name and its window as
     * instants. Projected from `EventCreated` and `EventRescheduled` by
     * `Listeners\ProjectEventSummary`, never read from Event's tables
     * (ADR-0004); the backfill below is the one read-only exception, like the
     * table's own (2026_10_06_200000). All three are nullable: a row projected
     * from an admission alone knows none of them until a replay fills them.
     */
    public function up(): void
    {
        Schema::table('community_event_summaries', function (Blueprint $table): void {
            $table->string('name')->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
        });

        if (! Schema::hasTable('events')) {
            return;
        }

        DB::table('events')->orderBy('id')->chunk(500, function ($events): void {
            foreach ($events as $event) {
                DB::table('community_event_summaries')
                    ->where('brand_id', $event->brand_id)
                    ->where('event_id', $event->id)
                    ->update([
                        'name' => $event->name,
                        'starts_at' => Carbon::parse($event->starts_at, $event->timezone)->utc(),
                        'ends_at' => Carbon::parse($event->ends_at, $event->timezone)->utc(),
                    ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('community_event_summaries', function (Blueprint $table): void {
            $table->dropColumn(['name', 'starts_at', 'ends_at']);
        });
    }
};
