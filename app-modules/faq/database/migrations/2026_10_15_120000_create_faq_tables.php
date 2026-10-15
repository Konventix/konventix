<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FAQ (D-FAQ-01, D-FAQ-04). A category holds questions; an answer is
     * Markdown. `slug` is the public anchor and must be unique per brand
     * ACROSS both tables — a constraint cannot span two tables, so the
     * Actions enforce it under an advisory lock (`FaqSlugs`), and each table
     * carries its own unique index as the backstop for same-table races.
     * `reference` is the importer's idempotency key (`eventula:help-entry:14`).
     * `published_at` null = draft.
     */
    public function up(): void
    {
        Schema::create('faq_categories', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('slug', 140);
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestampTz('published_at')->nullable();
            $table->string('reference', 120)->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'slug']);
            $table->unique(['brand_id', 'reference']);
        });

        Schema::create('faq_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('category_id')->constrained('faq_categories')->cascadeOnDelete();
            $table->string('question', 300);
            $table->string('slug', 160);
            $table->text('answer');
            $table->string('visibility', 16)->default('public');
            $table->unsignedInteger('position')->default(0);
            $table->timestampTz('published_at')->nullable();
            $table->string('reference', 120)->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'slug']);
            $table->unique(['brand_id', 'reference']);
            $table->index(['category_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('faq_entries');
        Schema::dropIfExists('faq_categories');
    }
};
