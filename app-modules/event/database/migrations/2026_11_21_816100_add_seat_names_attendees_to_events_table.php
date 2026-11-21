<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The per-event switch for handles among attendees (#817, ADR-0089, amendment #817): whether
 * a signed-in attendee of the event sees the handle on every occupied place of
 * its seat plan, whatever the occupant chose for the public plan. Defaults every
 * existing event to false, like `seat_names_public`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->boolean('seat_names_attendees')->default(false)->after('seat_names_public');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table): void {
            $table->dropColumn('seat_names_attendees');
        });
    }
};
