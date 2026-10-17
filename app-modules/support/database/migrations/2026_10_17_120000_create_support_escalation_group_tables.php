<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Escalation groups and role targets (#495).
     *
     * `operator_id` and `user_id` are plain ULIDs without a foreign key:
     * the operator and the account belong to other modules (ADR-0014). The
     * three pivot tables have composite keys and no id of their own, so they
     * have no model; Support reads and writes them with the query builder.
     * Deleting a group cascades to its members and to the stages that used
     * it; a stage left without a target stays.
     */
    public function up(): void
    {
        Schema::create('support_escalation_groups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('operator_id');
            $table->string('name', 100);
            $table->timestamps();

            $table->unique(['operator_id', 'name']);
        });

        // Backstop for the case-insensitive rule: "Technik" and "technik" collide.
        DB::statement('create unique index support_escalation_groups_operator_lower_name_unique on support_escalation_groups (operator_id, lower(name))');

        Schema::create('support_escalation_group_members', function (Blueprint $table): void {
            $table->foreignUlid('group_id')->constrained('support_escalation_groups')->cascadeOnDelete();
            $table->ulid('user_id');

            $table->primary(['group_id', 'user_id']);
        });

        Schema::create('support_escalation_stage_groups', function (Blueprint $table): void {
            $table->foreignUlid('stage_id')->constrained('support_escalation_stages')->cascadeOnDelete();
            $table->foreignUlid('group_id')->constrained('support_escalation_groups')->cascadeOnDelete();

            $table->primary(['stage_id', 'group_id']);
        });

        Schema::create('support_escalation_stage_roles', function (Blueprint $table): void {
            $table->foreignUlid('stage_id')->constrained('support_escalation_stages')->cascadeOnDelete();
            $table->string('role_key', 300);

            $table->primary(['stage_id', 'role_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_escalation_stage_roles');
        Schema::dropIfExists('support_escalation_stage_groups');
        Schema::dropIfExists('support_escalation_group_members');
        Schema::dropIfExists('support_escalation_groups');
    }
};
