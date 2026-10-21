<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Commerce's own read model of when an event starts (ADR-0004, F5c,
     * D-COM-32): the pickup reminder goes out the morning before, in the
     * event's own zone, so Commerce needs the start and the zone without
     * reading Event's tables. One row per event, upserted by `event_id` from
     * `EventCreated`, `EventRescheduled`, `EventDetailsUpdated` and
     * `EventCancelled`; `event:replay-details --with-state` rebuilds it.
     *
     * `starts_at` is the organiser's wall clock in `timezone` (ADR-0027),
     * stored exactly as Event stores it, so the instant is derived the way
     * `Event::startsAtInstant()` derives it. `name` is display data for the
     * reminder; `cancelled_at` makes the reminder skip an event that will not
     * take place. Foreign ids are plain ULIDs with no foreign key (ADR-0014).
     */
    public function up(): void
    {
        Schema::create('commerce_event_schedules', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();

            $table->ulid('event_id')->unique();
            $table->string('name')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();

            $table->index(['brand_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commerce_event_schedules');
    }
};
