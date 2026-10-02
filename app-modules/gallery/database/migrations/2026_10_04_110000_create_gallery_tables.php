<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Galleries (ADR-0077, D-GAL-01). `event_id` is a plain ULID (ADR-0014);
     * names and dates of events come from `gallery_event_summaries`, fed by
     * Event's contract events. Images reference Platform media by ULID and
     * carry their own `storage_epoch`: an image behind its gallery's epoch
     * is still on keys that were public (D-GAL-06) and is being moved.
     *
     * `sort_key`: `m########` for an order the organiser set by hand,
     * `n{capture time YmdHis}{ulid}` otherwise (undated images last) — one
     * string column so the public grid can cursor-paginate on
     * `(sort_key, id)`.
     *
     * The cover is one of the gallery's own images (FK below, null on
     * delete), so a cover always shares its gallery's protection.
     */
    public function up(): void
    {
        Schema::create('galleries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id')->nullable()->index();
            $table->string('name', 120);
            $table->string('slug', 140);
            $table->string('description', 500)->nullable();
            $table->ulid('cover_image_id')->nullable();
            $table->string('visibility', 16)->default('public');
            $table->string('comment_mode', 16)->default('open');
            $table->string('state', 16)->default('draft');
            $table->timestampTz('published_at')->nullable();
            $table->unsignedInteger('storage_epoch')->default(1);
            $table->timestamps();

            $table->unique(['brand_id', 'slug']);
            $table->index(['brand_id', 'state', 'published_at']);
        });

        Schema::create('gallery_images', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('gallery_id')->constrained('galleries')->cascadeOnDelete();
            $table->ulid('media_item_id');
            $table->string('original_filename')->nullable();
            $table->string('sort_key', 48);
            $table->string('caption', 300)->nullable();
            $table->string('alt_text', 255)->nullable();
            $table->timestampTz('captured_at')->nullable();
            $table->string('processing_state', 16)->default('pending');
            $table->unsignedInteger('storage_epoch')->default(1);
            $table->timestamps();

            $table->index(['gallery_id', 'processing_state', 'sort_key', 'id'], 'gallery_images_grid_index');
        });

        Schema::table('galleries', function (Blueprint $table): void {
            $table->foreign('cover_image_id')->references('id')->on('gallery_images')->nullOnDelete();
        });

        Schema::create('gallery_event_summaries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id')->unique();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('galleries', fn (Blueprint $table) => $table->dropForeign(['cover_image_id']));
        Schema::dropIfExists('gallery_event_summaries');
        Schema::dropIfExists('gallery_images');
        Schema::dropIfExists('galleries');
    }
};
