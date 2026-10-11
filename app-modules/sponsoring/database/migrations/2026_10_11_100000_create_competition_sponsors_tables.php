<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sponsoring's copy of every competition and each competition's ordered
     * pick of sponsors (competition sponsors and prizes design §3).
     *
     * `competition_id` and `event_id` are Competition's and Event's keys:
     * plain ULIDs, no FK (ADR-0014). `competition_sponsors.sponsor_id`
     * cascades, but `DeleteSponsor` refuses while a selection exists
     * (D-CSP-08), so the cascade is only reached by a brand deletion. The
     * `sponsor_id` index serves that guard and the cascade, which cannot use
     * the unique key leading with `competition_id`.
     */
    public function up(): void
    {
        Schema::create('sponsoring_competition_summaries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('competition_id');
            $table->ulid('event_id');
            $table->string('name');
            $table->string('status', 32);
            $table->timestamps();

            $table->unique(['brand_id', 'competition_id']);
            $table->index(['brand_id', 'event_id']);
        });

        Schema::create('competition_sponsors', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('competition_id');
            $table->foreignUlid('sponsor_id')->constrained('sponsors')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->timestamps();

            $table->unique(['competition_id', 'sponsor_id']);
            $table->index(['brand_id', 'competition_id', 'position']);
            $table->index('sponsor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_sponsors');
        Schema::dropIfExists('sponsoring_competition_summaries');
    }
};
