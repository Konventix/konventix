<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The projection of a plan's seat rows (ADR-0090, D-RES-09): one row per
     * `seatRows` entry of a plan document, the row's id the entry's id.
     * Written only by `SavePlan` through `Plans\SeatRowProjector`; geometry
     * stays in the document, the row carries what a booking reader needs
     * without parsing it — the label the buyer sees, the groups-only switch
     * and the number of live places (`seat_count`).
     *
     * `event_id` is copied from the plan so "the rows of an event" is one
     * indexed read; it is a plain ULID like every cross-module column
     * (ADR-0014). `deleted_at` is `SoftDeletes`: a row the organiser dissolved
     * keeps its id so the booking history of a row claim still finds it.
     *
     * The label is unique per plan among live rows, ignoring case — a partial
     * unique index on `lower(label)`, which Blueprint cannot express. It is
     * checked row by row inside the upsert, so `SeatRowProjector` frees the
     * labels of renamed rows first, the way `SavePlan` frees changed refs.
     * The row holds no personal data (ADR-0090, design §12).
     */
    public function up(): void
    {
        Schema::create('resource_seat_rows', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('plan_id')->constrained('resource_plans')->cascadeOnDelete();
            $table->ulid('event_id');

            $table->string('label', 40);
            $table->boolean('groups_only')->default(false);

            // Live places in the row; always at least two while the row is
            // live (PlanInvariants).
            $table->unsignedInteger('seat_count')->default(0);

            $table->softDeletes();
            $table->timestamps();

            $table->index(['plan_id']);
            $table->index(['brand_id', 'event_id']);
        });

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX resource_seat_rows_plan_label_unique
            ON resource_seat_rows (plan_id, lower(label))
            WHERE deleted_at IS NULL
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS resource_seat_rows_plan_label_unique');

        Schema::dropIfExists('resource_seat_rows');
    }
};
