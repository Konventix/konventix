<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A competition's prizes (competition sponsors and prizes design §3):
     * presentation only, in the organizer's order.
     *
     * `image_media_id` and `sponsor_id` are Platform's and Sponsoring's keys:
     * plain ULIDs with no FK (ADR-0014, ruling R2). What keeps a picture in
     * the library is the usage `SaveCompetitionPrizes` records; what keeps a
     * sponsor is Sponsoring's delete guard, which counts these rows through
     * Platform's `SponsorUsage`. Competitions are never deleted, so the
     * cascade is only reached by a brand deletion.
     */
    public function up(): void
    {
        Schema::create('competition_prizes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('competition_id')->constrained('competitions')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('placement', 60);
            $table->string('prize', 160);
            $table->string('description', 500)->nullable();
            $table->ulid('image_media_id')->nullable();
            $table->ulid('sponsor_id')->nullable();
            $table->timestamps();

            $table->index(['competition_id', 'position']);
            $table->index(['brand_id', 'sponsor_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_prizes');
    }
};
