<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `competition_team_members` is unique on `(competition_team_id,
     * user_id)`, which serves a team's roster but not "which teams is this
     * person on" — what the tournament pages' viewer, the hub cards, the
     * roster and side-membership checks, the account merge and the erasure
     * ask (0.24.0 §4d index review).
     * The table grows with every player. It is small today, so a plain
     * `CREATE INDEX` inside the migration's transaction is fine; past a few
     * hundred thousand rows a change like this wants `CONCURRENTLY`.
     */
    public function up(): void
    {
        // A plain CREATE INDEX takes a SHARE lock: it queues behind every open
        // transaction on the table, and every write queues behind it. Give up
        // after 5 s rather than stall the site; the migrate Job fails and can
        // be re-run. LOCAL to this migration's own transaction (Postgres runs
        // each migration in one), so nothing else inherits it.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('competition_team_members', function (Blueprint $table): void {
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('competition_team_members', function (Blueprint $table): void {
            $table->dropIndex(['user_id']);
        });
    }
};
