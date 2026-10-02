<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Comments, reactions and reports as one Platform service (ADR-0076,
     * D-INT-01). The subject is a `(module, subject_type, subject_id)`
     * triple — the shape `media_usages` and the old per-module tables used —
     * so no module's table is a foreign key here. A reaction or report on a
     * comment names `('platform', 'comment', <comment id>)`.
     *
     * `event_id` is copied from `SubjectType::describe()` at write time so the
     * console's moderation queue can filter by event without asking every
     * module (spec §4). Plain ULIDs for accounts (ADR-0014).
     */
    public function up(): void
    {
        Schema::create('interaction_comments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('module', 32);
            $table->string('subject_type', 32);
            $table->ulid('subject_id');
            $table->ulid('event_id')->nullable();
            // Thread root (D-INT-03: one reply level). Self-FK below, in a
            // second call (`.ai/rules/models.md`).
            $table->ulid('parent_id')->nullable();
            // Null after the author's account is deleted: the text stays.
            $table->ulid('author_user_id')->nullable()->index();
            $table->text('body');
            $table->string('state', 16);
            $table->unsignedInteger('reaction_count')->default(0);
            $table->unsignedInteger('report_count')->default(0);
            $table->ulid('moderated_by_user_id')->nullable();
            $table->timestampTz('moderated_at')->nullable();
            $table->timestamps();

            $table->index(['module', 'subject_type', 'subject_id', 'parent_id', 'created_at'], 'interaction_comments_thread_index');
            $table->index(['brand_id', 'state']);
        });

        Schema::table('interaction_comments', function (Blueprint $table): void {
            $table->foreign('parent_id')->references('id')->on('interaction_comments')->cascadeOnDelete();
        });

        Schema::create('interaction_reactions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('user_id');
            $table->string('target_kind', 16);
            $table->string('module', 32);
            $table->string('subject_type', 32);
            $table->ulid('subject_id');
            $table->timestamp('created_at')->useCurrent();

            // D-INT-04: one like per person and target.
            $table->unique(['user_id', 'module', 'subject_type', 'subject_id'], 'interaction_reactions_target_unique');
            $table->index(['module', 'subject_type', 'subject_id']);
        });

        Schema::create('interaction_reports', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('reporter_user_id');
            $table->string('module', 32);
            $table->string('subject_type', 32);
            $table->ulid('subject_id');
            $table->ulid('event_id')->nullable();
            $table->string('reason', 24);
            $table->string('note', 500)->nullable();
            $table->string('state', 16)->default('open');
            $table->string('resolution', 24)->nullable();
            $table->ulid('resolved_by_user_id')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestamps();

            // D-INT-06: at most once per person and target.
            $table->unique(['reporter_user_id', 'module', 'subject_type', 'subject_id'], 'interaction_reports_target_unique');
            $table->index(['brand_id', 'state', 'created_at']);
            $table->index(['module', 'subject_type', 'subject_id', 'state']);
        });

        Schema::create('interaction_subject_counters', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->string('module', 32);
            $table->string('subject_type', 32);
            $table->ulid('subject_id');
            // Recounted by the actions, never incremented (D-INT-04).
            $table->unsignedInteger('reaction_count')->default(0);
            $table->unsignedInteger('comment_count')->default(0);
            $table->unsignedInteger('open_report_count')->default(0);
            $table->timestamps();

            $table->unique(['module', 'subject_type', 'subject_id'], 'interaction_subject_counters_target_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interaction_subject_counters');
        Schema::dropIfExists('interaction_reports');
        Schema::dropIfExists('interaction_reactions');
        Schema::dropIfExists('interaction_comments');
    }
};
