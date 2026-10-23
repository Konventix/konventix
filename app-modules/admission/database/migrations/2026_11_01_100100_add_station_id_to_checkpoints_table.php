<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The station of the event's plan a door stands at (D-ADM-09, #620): a
     * plain ULID into Admission's own `admission_event_stations`, nullable and
     * without a foreign key (ADR-0014) — the station may leave the plan while
     * the binding stays, and the Checkpoints tab then says so. Several doors
     * may share one station; a door has at most one. Not a policy of the door
     * and not what its devices are trusted with (`hands_over_pickups` stays
     * its own switch, ADR-0087 point 10): it only says where the door is.
     */
    public function up(): void
    {
        Schema::table('checkpoints', function (Blueprint $table): void {
            $table->ulid('station_id')->nullable()->after('hands_over_pickups');
        });
    }

    public function down(): void
    {
        Schema::table('checkpoints', function (Blueprint $table): void {
            $table->dropColumn('station_id');
        });
    }
};
