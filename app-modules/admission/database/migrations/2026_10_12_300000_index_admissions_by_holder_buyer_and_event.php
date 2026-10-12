<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admissions were indexed by registration, assignment and reduction,
     * never by the person or the event (0.24.0 §4d index review), and the
     * table grows with every ticket sold.
     *
     * - `holder_user_id`: the hub's ticket link, the claim flow, the event
     *   audiences and the GDPR handler ask for one holder's tickets.
     * - `buyer_user_id`: the GDPR handler's tickets bought for others.
     * - `event_id`: the entrance device, the event audiences, the presence
     *   replay and the event summary projection ask for one event's tickets.
     *
     * Single columns: each is a ULID nearly unique to its rows, and the GDPR
     * and replay paths read without the brand scope, so a leading `brand_id`
     * would only cost them the index. The table is small today, so a plain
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

        Schema::table('admissions', function (Blueprint $table): void {
            $table->index('holder_user_id');
            $table->index('buyer_user_id');
            $table->index('event_id');
        });
    }

    public function down(): void
    {
        Schema::table('admissions', function (Blueprint $table): void {
            $table->dropIndex(['event_id']);
            $table->dropIndex(['buyer_user_id']);
            $table->dropIndex(['holder_user_id']);
        });
    }
};
