<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Resources' read model of which venues an event happens at (D-EVT-15:
     * many, one primary), so the plan dialog can offer them without reading
     * Event's tables (ADR-0004). Projected from `VenueAssigned`,
     * `VenueUnassigned` and `VenueUpdated`; `event:replay-details` rebuilds
     * it. Event and venue are other modules' rows: plain ULIDs, no FK
     * (ADR-0014).
     */
    public function up(): void
    {
        Schema::create('resource_event_venues', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id');
            $table->ulid('venue_id');
            $table->string('name');
            $table->string('city')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();

            $table->unique(['brand_id', 'event_id', 'venue_id']);
            $table->index('venue_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_event_venues');
    }
};
