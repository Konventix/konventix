<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Notice chains (#649 AP3, D-NTF-01..05/-07/-10/-11): the generic form of
     * Support's escalation tables (design 2026-10-15 §4), per operator and
     * notice type.
     *
     * `operator_id`, `brand_id` and `user_id` are plain ULIDs without a
     * foreign key: the operator, the brand and the account belong to other
     * modules (ADR-0014). The pivot tables have composite keys and no id of
     * their own, so they have no model; Messaging reads and writes them with
     * the query builder. Deleting a group cascades to its members and to the
     * stages that used it; a stage left without a target stays and is warned
     * about on the page.
     *
     * Two unique keys carry the idempotency of D-ESC-10: a notice exists once
     * per `(notice_type, dedupe_key)`, and a stage is reached once per
     * `(notice_id, stage_position)`.
     *
     * Additive only: Support's `support_escalation_*` tables stay until AP4
     * has moved Support onto these and 0.38.0 drops them.
     */
    public function up(): void
    {
        Schema::create('messaging_notice_groups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('operator_id');
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['operator_id', 'name']);
        });

        // Backstop for the case-insensitive rule: "Technik" and "technik" collide.
        DB::statement('create unique index messaging_notice_groups_operator_lower_name_unique on messaging_notice_groups (operator_id, lower(name))');

        Schema::create('messaging_notice_group_members', function (Blueprint $table): void {
            $table->foreignUlid('group_id')->constrained('messaging_notice_groups')->cascadeOnDelete();
            $table->ulid('user_id');

            $table->primary(['group_id', 'user_id']);
        });

        Schema::create('messaging_chain_stages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('operator_id');
            $table->string('notice_type', 100);
            $table->unsignedSmallInteger('position');
            $table->unsignedInteger('delay_minutes');
            $table->boolean('pause_at_night')->default(false);
            // Null: every brand of the operator (D-NTF-03).
            $table->jsonb('brand_ids')->nullable();
            // D-NTF-10/-11: whoever is on call when the stage fires.
            $table->boolean('includes_on_call')->default(false);
            $table->timestamps();

            $table->unique(['operator_id', 'notice_type', 'position']);
        });

        Schema::create('messaging_chain_stage_members', function (Blueprint $table): void {
            $table->foreignUlid('stage_id')->constrained('messaging_chain_stages')->cascadeOnDelete();
            $table->ulid('user_id');

            $table->primary(['stage_id', 'user_id']);
        });

        Schema::create('messaging_chain_stage_roles', function (Blueprint $table): void {
            $table->foreignUlid('stage_id')->constrained('messaging_chain_stages')->cascadeOnDelete();
            $table->string('role_key', 300);

            $table->primary(['stage_id', 'role_key']);
        });

        Schema::create('messaging_chain_stage_groups', function (Blueprint $table): void {
            $table->foreignUlid('stage_id')->constrained('messaging_chain_stages')->cascadeOnDelete();
            $table->foreignUlid('group_id')->constrained('messaging_notice_groups')->cascadeOnDelete();

            $table->primary(['stage_id', 'group_id']);
        });

        Schema::create('messaging_notice_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('operator_id');
            $table->string('notice_type', 100);
            $table->string('delivery_mode', 20);
            $table->timestamps();

            $table->unique(['operator_id', 'notice_type']);
        });

        Schema::create('messaging_notices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('notice_type', 100);
            $table->ulid('operator_id');
            // Null: a subject without a brand (a console filing, ADR-0063).
            $table->ulid('brand_id')->nullable();
            $table->string('subject_type', 100);
            $table->string('subject_id', 64);
            $table->string('dedupe_key', 255);
            // The mode the notice was raised in (D-NTF-05), kept so a later
            // change of the setting does not turn a summary entry into a chain.
            $table->string('delivery_mode', 20);
            $table->unsignedSmallInteger('stage_reached')->default(0);
            $table->timestamp('next_stage_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->ulid('acknowledged_by_user_id')->nullable();
            $table->jsonb('payload');
            $table->timestamp('summarised_at')->nullable();
            $table->timestamps();

            // The dedupe key is the module's (`payment-failed:{orderId}`),
            // unique within its type.
            $table->unique(['notice_type', 'dedupe_key']);
            $table->index(['subject_type', 'subject_id']);
        });

        // Partial: the every-minute tick looks at the few rows with a clock,
        // and the hourly summary at the few entries not summarised yet.
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS messaging_notices_next_stage_index
            ON messaging_notices (next_stage_at)
            WHERE next_stage_at IS NOT NULL
        SQL);
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS messaging_notices_summary_index
            ON messaging_notices (operator_id, notice_type, created_at)
            WHERE delivery_mode = 'daily_summary' AND summarised_at IS NULL
        SQL);

        Schema::create('messaging_notice_stage_runs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('notice_id')->constrained('messaging_notices')->cascadeOnDelete();
            $table->unsignedSmallInteger('stage_position');
            $table->jsonb('notified_user_ids');
            $table->jsonb('skipped_user_ids');
            // D-NTF-11: the stage named the on-call roster and it was empty.
            $table->boolean('on_call_gap')->default(false);
            $table->timestamp('reached_at');

            // The idempotency key of D-ESC-10: a stage is reached once.
            $table->unique(['notice_id', 'stage_position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_notice_stage_runs');
        Schema::dropIfExists('messaging_notices');
        Schema::dropIfExists('messaging_notice_settings');
        Schema::dropIfExists('messaging_chain_stage_groups');
        Schema::dropIfExists('messaging_chain_stage_roles');
        Schema::dropIfExists('messaging_chain_stage_members');
        Schema::dropIfExists('messaging_chain_stages');
        Schema::dropIfExists('messaging_notice_group_members');
        Schema::dropIfExists('messaging_notice_groups');
    }
};
