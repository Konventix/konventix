<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The row a seat is in (ADR-0090, #615): `ResourceBookingConfirmed` and
     * its siblings carry `seatRowId` / `seatRowLabel` since the row display,
     * so the ticket page, the PDF, the attendee list and the check-in desk can
     * say "Reihe 3, Platz 4" — or, for a row ticket's holder who has not
     * picked yet, "Reihe 3 – Platz noch nicht gewählt" — without reading
     * Resources' tables (ADR-0004). Null for a place in no row, which is every
     * row that existed before; `resources:replay-seats` backfills the rest.
     * Both columns hold the plan's wording, not personal data.
     */
    public function up(): void
    {
        foreach (['admission_seats', 'admission_registration_seats'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->ulid('seat_row_id')->nullable();
                $table->string('seat_row_label', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['admission_seats', 'admission_registration_seats'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropColumn(['seat_row_id', 'seat_row_label']);
            });
        }
    }
};
