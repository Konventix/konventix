<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which catalogue server a deployment ran on (spec B12). A deleted
     * server leaves its past deployments in place (`nullOnDelete`). The
     * partial unique index is the double-booking rule in the database:
     * one non-terminal deployment per catalogue server. The states are the
     * terminal ones of `DeploymentState` (released, failed, expired); the
     * migration spells them out so a later enum change cannot rewrite what
     * this index meant.
     */
    public function up(): void
    {
        Schema::table('game_ops_deployments', function (Blueprint $table): void {
            $table->foreignUlid('static_server_id')->nullable()->constrained('game_ops_static_servers')->nullOnDelete();
        });

        DB::statement("CREATE UNIQUE INDEX game_ops_deployments_static_server_busy ON game_ops_deployments (static_server_id) WHERE static_server_id IS NOT NULL AND state NOT IN ('released', 'failed', 'expired')");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS game_ops_deployments_static_server_busy');

        Schema::table('game_ops_deployments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('static_server_id');
        });
    }
};
