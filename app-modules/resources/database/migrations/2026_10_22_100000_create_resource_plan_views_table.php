<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The organiser's named views of a plan (D-RES-03): a quarter turn and a
     * pan and zoom the organiser saved ad hoc from the plan view ("Stage",
     * "Entrance"), shared by everyone who may view the plan. Not part of the
     * plan document: the document and its export format stay as they are, a
     * preset is a row of its own and moves with no version of the plan.
     *
     * `pan_x`/`pan_y` are plan millimetres, the plan point shown at the centre
     * of the view, and `zoom` the scene's unitless zoom; `quarter_turns` is the
     * clockwise turn on screen (0..3, D-RES-02). `station_id` names the station
     * the view was taken from, when it was: a plain ULID like every reference
     * that must outlive its target (stations are soft-deleted and projected
     * again on every save), so a preset never dangles on a removed station, it
     * only stops highlighting one. `created_by` is the author, nulled on
     * erasure; it decides who may rename or delete the preset beside
     * `manage-plans`.
     */
    public function up(): void
    {
        Schema::create('resource_plan_views', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('plan_id')->constrained('resource_plans')->cascadeOnDelete();

            $table->string('name', 80);
            $table->unsignedTinyInteger('quarter_turns');
            $table->integer('pan_x');
            $table->integer('pan_y');
            $table->double('zoom');
            $table->ulid('station_id')->nullable();
            $table->ulid('created_by')->nullable();

            $table->timestamps();

            $table->unique(['plan_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_plan_views');
    }
};
