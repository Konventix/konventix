<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The projection of a plan's station elements (ADR-0086, D-RES-01): one
     * row per `station` element of a plan document, the row's id the
     * element's id. Written only by `SavePlan`, `PublishPlan` and
     * `UnpublishPlan`; geometry stays in the document, the row carries what a
     * reader needs without parsing it — the name and type, the *world*
     * position and heading, and the two switches that decide whether the
     * station is offered at all.
     *
     * `event_id` is copied from the plan so "the stations of an event" is
     * one indexed read; it is a plain ULID like every cross-module column
     * (ADR-0014). `is_published` is the plan's state copied onto the row, as
     * for `resources` (design §4.2). `deleted_at` is `SoftDeletes`: a station
     * the operator removed keeps its id, so a consumer that remembered it
     * (Commerce's pickup point) can still be told it is gone.
     */
    public function up(): void
    {
        Schema::create('resource_stations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('plan_id')->constrained('resource_plans')->cascadeOnDelete();
            $table->ulid('event_id');

            $table->string('name');
            $table->string('type', 32);

            // World position of the station's origin in integer millimetres,
            // Y down, and its heading in degrees clockwise from the plan's
            // top edge, normalised to [0, 360) (ADR-0086).
            $table->integer('x_mm');
            $table->integer('y_mm');
            $table->double('heading_degrees');

            $table->boolean('active')->default(true);
            $table->boolean('is_published')->default(false);

            $table->softDeletes();
            $table->timestamps();

            $table->index(['plan_id']);
            $table->index(['brand_id', 'event_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_stations');
    }
};
