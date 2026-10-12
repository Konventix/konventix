<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The hub's announcements card asks for one event's three newest live
     * entries (`event_id = ? AND type IN (…) AND published_at <= now()
     * ORDER BY published_at DESC LIMIT 3`), and `(brand_id, type,
     * published_at)` cannot narrow to the event (0.24.0 §4d index review).
     * `(event_id, published_at)` reads the newest first and stops after
     * three; `type` stays a filter, because an `IN` on a middle column would
     * cost the index its order. The table is small today, so a plain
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

        Schema::table('content_entries', function (Blueprint $table): void {
            $table->index(['event_id', 'published_at']);
        });
    }

    public function down(): void
    {
        Schema::table('content_entries', function (Blueprint $table): void {
            $table->dropIndex(['event_id', 'published_at']);
        });
    }
};
