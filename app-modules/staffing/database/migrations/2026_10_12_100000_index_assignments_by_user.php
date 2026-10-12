<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `ForgetCrewSectionCache::crewKeysOf()` looks up a person's accepted
     * assignments across every brand on each profile update (and the replay
     * of one), by `user_id` and `state`. The existing indexes lead with
     * `brand_id` or `shift_role_id`, so that lookup was a scan.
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

        Schema::table('assignments', function (Blueprint $table): void {
            $table->index(['user_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::table('assignments', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'state']);
        });
    }
};
