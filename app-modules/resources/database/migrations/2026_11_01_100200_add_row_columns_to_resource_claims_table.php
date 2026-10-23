<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The schema of a row claim (ADR-0090, design §4.4), added ahead of any
     * behaviour so the plan save's `row_booked` conflict is testable now and
     * the slices that book rows (#612 onwards) share one schema:
     *
     * - `seat_row_id` — the row the claim holds; null for a single claim;
     * - `row_seats_min` / `row_seats_max` — the size range of the row grant
     *   the claim was made from; both null for a single claim;
     * - `group_name` — the clan or team name the buyer shows on the row,
     *   at most 40 characters. Free text, so it joins the claim's GDPR
     *   export and erasure with the slice that writes it (#615).
     *
     * Nothing writes these columns in this migration's slice.
     */
    public function up(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->ulid('seat_row_id')->nullable();
            $table->unsignedSmallInteger('row_seats_min')->nullable();
            $table->unsignedSmallInteger('row_seats_max')->nullable();
            $table->string('group_name', 40)->nullable();

            $table->index(['seat_row_id']);
        });
    }

    public function down(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->dropIndex(['seat_row_id']);
            $table->dropColumn(['seat_row_id', 'row_seats_min', 'row_seats_max', 'group_name']);
        });
    }
};
