<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Escalation (#464, design 2026-10-15 §4).
     *
     * `operator_id` and `user_id` are plain ULIDs without a foreign key:
     * the operator and the account belong to other modules (ADR-0014). The
     * members table has a composite key and no id of its own, so it has no
     * model; Support reads and writes it with the query builder.
     */
    public function up(): void
    {
        Schema::create('support_escalation_stages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('operator_id');
            $table->unsignedSmallInteger('position');
            $table->unsignedInteger('delay_minutes');
            $table->boolean('pause_at_night')->default(false);
            $table->timestamps();

            $table->unique(['operator_id', 'position']);
        });

        Schema::create('support_escalation_stage_members', function (Blueprint $table): void {
            $table->foreignUlid('stage_id')->constrained('support_escalation_stages')->cascadeOnDelete();
            $table->ulid('user_id');

            $table->primary(['stage_id', 'user_id']);
        });

        Schema::create('support_request_escalations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('support_request_id')->constrained('support_requests')->cascadeOnDelete();
            $table->unsignedSmallInteger('stage_position');
            $table->jsonb('notified_user_ids');
            $table->jsonb('skipped_user_ids');
            $table->timestamp('escalated_at');

            // The idempotency key of D-ESC-10: a stage is reached once.
            $table->unique(['support_request_id', 'stage_position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_request_escalations');
        Schema::dropIfExists('support_escalation_stage_members');
        Schema::dropIfExists('support_escalation_stages');
    }
};
