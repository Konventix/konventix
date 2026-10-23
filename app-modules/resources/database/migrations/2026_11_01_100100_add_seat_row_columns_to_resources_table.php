<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The row a place is in and its position there (ADR-0090, D-RES-09),
     * derived by `SavePlan` from the document's `seatRowId` and the natural
     * order of the refs. A plain ULID, no foreign key: like `zone_id` and
     * `group_id` it names a document entry, and a dissolved row stays in
     * `resource_seat_rows` as a soft-deleted row anyway. The index serves the
     * row-hold candidate query (design §6.2, R5).
     */
    public function up(): void
    {
        Schema::table('resources', function (Blueprint $table): void {
            $table->ulid('seat_row_id')->nullable();
            $table->unsignedInteger('seat_row_position')->nullable();

            $table->index(['seat_row_id']);
        });
    }

    public function down(): void
    {
        Schema::table('resources', function (Blueprint $table): void {
            $table->dropIndex(['seat_row_id']);
            $table->dropColumn(['seat_row_id', 'seat_row_position']);
        });
    }
};
