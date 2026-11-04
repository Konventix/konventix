<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lanes of a checkpoint (#655, D-BDG-13): the "Spuren" of a door, so a
 * scanner and a label printer can be paired on one lane. A lane belongs to
 * exactly one checkpoint and goes with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_checkpoint_lanes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('checkpoint_id')->constrained('checkpoints')->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['checkpoint_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_checkpoint_lanes');
    }
};
