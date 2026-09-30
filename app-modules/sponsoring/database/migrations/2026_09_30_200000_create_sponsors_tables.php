<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A brand's sponsors and each event's ordered pick of them (event
     * sponsors design §3).
     *
     * The logo columns hold media-library ULIDs as plain `ulid` without a
     * foreign key, the way every module outside Platform stores one
     * (ADR-0014, ADR-0035): what keeps a used logo in the library is the
     * usage `CreateSponsor`/`UpdateSponsor` record, which `DeleteMediaItem`
     * refuses to break. `event_id` is Event's key and a plain ULID for the
     * same reason. `event_sponsors.sponsor_id` cascades, but `DeleteSponsor`
     * refuses while a selection exists (D-SPO-05), so the cascade is only
     * reached by a brand deletion.
     */
    public function up(): void
    {
        Schema::create('sponsors', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('url', 2048);
            $table->ulid('logo_media_id');
            $table->ulid('logo_dark_media_id')->nullable();
            $table->text('description')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['brand_id', 'name']);
        });

        Schema::create('event_sponsors', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id');
            $table->foreignUlid('sponsor_id')->constrained('sponsors')->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->timestamps();

            $table->unique(['event_id', 'sponsor_id']);
            $table->index(['brand_id', 'event_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_sponsors');
        Schema::dropIfExists('sponsors');
    }
};
