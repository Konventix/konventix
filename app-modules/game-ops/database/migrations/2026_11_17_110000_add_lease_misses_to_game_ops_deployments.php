<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How many reconcile ticks in a row read the deployment's lease as "not
     * found" without Spawnpoint's own answer (C2, RUN-02): an ingress or a
     * proxy may answer 404 while the lease still exists. Two in a row count
     * as gone; any lease answer resets it. `0` for every existing row: none
     * has been observed that way.
     */
    public function up(): void
    {
        Schema::table('game_ops_deployments', function (Blueprint $table): void {
            $table->unsignedSmallInteger('lease_misses')->default(0)->after('lease_id');
        });
    }

    public function down(): void
    {
        Schema::table('game_ops_deployments', function (Blueprint $table): void {
            $table->dropColumn('lease_misses');
        });
    }
};
