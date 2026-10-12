<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The person- and event-scoped reads on registrations and their types
     * had no index but the primary key (0.24.0 §4d index review); both
     * tables grow with every event and every order.
     *
     * - `registrations (registrant_user_id, brand_id)`: "my registrations"
     *   and the messaging audiences ask by registrant under the brand scope;
     *   the GDPR export/erasure and the account merge ask by registrant
     *   without it. Registrant first serves
     *   both shapes — a brand alone is no selective prefix.
     * - `registrations (event_id, status)`: the attendee list and count,
     *   the event audiences and the console's stats ask for one event,
     *   mostly for the confirmed ones. An event belongs to one brand, so
     *   `brand_id` adds nothing in front of it.
     * - `registration_types (event_id)`: every offer and console list of an
     *   event.
     *
     * The tables are small today, so a plain `CREATE INDEX` inside the
     * migration's transaction is fine; past a few hundred thousand rows a
     * change like this wants `CREATE INDEX CONCURRENTLY` instead.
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

        Schema::table('registrations', function (Blueprint $table): void {
            $table->index(['registrant_user_id', 'brand_id']);
            $table->index(['event_id', 'status']);
        });

        Schema::table('registration_types', function (Blueprint $table): void {
            $table->index('event_id');
        });
    }

    public function down(): void
    {
        Schema::table('registration_types', function (Blueprint $table): void {
            $table->dropIndex(['event_id']);
        });

        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropIndex(['event_id', 'status']);
            $table->dropIndex(['registrant_user_id', 'brand_id']);
        });
    }
};
