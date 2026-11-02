<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * D-CHK-01 and D-CHK-06 (ADR-0094, #649): when an order ended as an
     * abandoned checkout (`OrderStatus::Abandoned`).
     *
     * - `orders.abandoned_at` — stamped by the checkout-grace sweep
     *   (`ExpireCarts`) in the transaction that sets the status, and by
     *   `commerce:reclassify-abandoned-orders` for the rows cancelled before
     *   0.37.0. Null on every other order. It is the clock of the thirty-day
     *   retention `commerce:purge-abandoned-checkouts` deletes by; `orders`
     *   has no `cancelled_at`, and `updated_at` moves with any later write.
     * - A partial index for that daily purge, so it reads the few abandoned
     *   rows and never scans the table — the shape of
     *   `orders_pending_registration_sweep_index`, and not `CONCURRENTLY`
     *   for the reasons given there.
     *
     * Additive only: no row is written here. The status value needs no
     * migration (`orders.status` is a plain string).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('abandoned_at')->nullable();
        });

        DB::statement(<<<'SQL'
            CREATE INDEX IF NOT EXISTS orders_abandoned_purge_index
            ON orders (abandoned_at)
            WHERE status = 'abandoned'
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS orders_abandoned_purge_index');

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('abandoned_at');
        });
    }
};
