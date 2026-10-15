<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Highest stage reached and when the next one is due. No backfill:
     * requests open at deploy time keep `next_escalation_at = null`, they
     * already notified everybody.
     */
    public function up(): void
    {
        Schema::table('support_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('escalation_stage')->default(0);
            $table->timestamp('next_escalation_at')->nullable();
        });

        // Partial: the every-minute tick looks at the few rows with a clock.
        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS support_requests_next_escalation_index
            ON support_requests (next_escalation_at)
            WHERE next_escalation_at IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS support_requests_next_escalation_index');

        Schema::table('support_requests', function (Blueprint $table): void {
            $table->dropColumn(['escalation_stage', 'next_escalation_at']);
        });
    }
};
