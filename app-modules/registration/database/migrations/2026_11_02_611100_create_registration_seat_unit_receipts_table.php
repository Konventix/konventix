<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The dedup ledger of `Platform\Seating\SeatUnitLedger` (#611, ADR-0090):
     * one row per applied `changeId` (a row move, a re-taken row), written in
     * the same transaction as the quota change it records, so the same
     * change applied twice acts once — the shape of
     * `quota_supply_change_receipts`. `id` IS the caller's `changeId`, the
     * primary key is the dedup key. The units before and after are kept so a
     * replay answers what the first call did. No `BelongsToBrand` and no
     * `brand_id`: only ever looked up by its own id, and it goes with its
     * registration.
     */
    public function up(): void
    {
        Schema::create('registration_seat_unit_receipts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('registration_id')->constrained('registrations')->cascadeOnDelete();
            $table->unsignedInteger('units_before');
            $table->unsignedInteger('units_after');
            $table->timestamp('created_at')->useCurrent();

            $table->index('registration_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_seat_unit_receipts');
    }
};
