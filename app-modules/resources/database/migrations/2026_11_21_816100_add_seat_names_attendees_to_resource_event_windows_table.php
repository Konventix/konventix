<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Resources' copy of `events.seat_names_attendees` (#817, ADR-0089, amendment #817),
     * carried by `EventSeatNamesPolicyChanged` like `seat_names_public`. Off
     * until the event says otherwise.
     */
    public function up(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->boolean('seat_names_attendees')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('resource_event_windows', function (Blueprint $table): void {
            $table->dropColumn('seat_names_attendees');
        });
    }
};
