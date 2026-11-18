<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Marks a registration type as the system-managed "Crew-Sitzplatz" type of
     * one seating category (#803): free, invite-only, one seating grant, kept
     * by `GrantCrewSeat` for the crew list's seats. The value is Resources'
     * category (a plain ULID, no FK, ADR-0014); null for every ordinary type.
     *
     * The unique index lets two concurrent grants meet at the database instead
     * of creating the type twice; Postgres allows any number of nulls. Additive
     * and reversible.
     */
    public function up(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->ulid('crew_seat_resource_type_id')->nullable();
            $table->unique(['brand_id', 'event_id', 'crew_seat_resource_type_id'], 'registration_types_crew_seat_unique');
        });
    }

    public function down(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->dropUnique('registration_types_crew_seat_unique');
            $table->dropColumn('crew_seat_resource_type_id');
        });
    }
};
