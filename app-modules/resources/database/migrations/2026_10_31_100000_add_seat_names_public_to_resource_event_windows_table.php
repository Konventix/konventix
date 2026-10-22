<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the event lets people who opted in be named on its public seat
     * plan (ADR-0089 §2), as Resources knows it (ADR-0004): Event's switch
     * `events.seat_names_public`, carried by `EventSeatNamesPolicyChanged`
     * and kept by `Listeners\ProjectEventWindow`.
     *
     * Defaults to false and is not backfilled: the switch is new, every
     * existing event is off, and a row that was never told stays off — the
     * safe direction. `event:replay-details` restates the real value.
     */
    public function up(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->boolean('seat_names_public')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->dropColumn('seat_names_public');
        });
    }
};
