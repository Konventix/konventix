<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two cart lookups without an index of their own (0.24.0 §4d index
     * review); the table grows with every checkout.
     *
     * - `(payer_user_id, brand_id)`: `carts_one_open_per_payer` covers the
     *   same columns but is partial (`WHERE status = 'open'`), and Postgres
     *   may only use a partial index when it can prove the predicate at plan
     *   time — under a generic plan behind PgBouncer `status` is a bound
     *   parameter and it cannot. The expired-cart query, the GDPR handler
     *   and the account merge also ask by payer for carts in any status, the
     *   last two without the brand scope, hence payer first.
     * - `checked_out_order_id`: the payment window asks which cart became an
     *   order.
     *
     * The table is small today, so a plain `CREATE INDEX` inside the
     * migration's transaction is fine; past a few hundred thousand rows a
     * change like this wants `CONCURRENTLY`.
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

        Schema::table('carts', function (Blueprint $table): void {
            $table->index(['payer_user_id', 'brand_id']);
            $table->index('checked_out_order_id');
        });
    }

    public function down(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->dropIndex(['checked_out_order_id']);
            $table->dropIndex(['payer_user_id', 'brand_id']);
        });
    }
};
