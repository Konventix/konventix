<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #359/#360 (ruling R3): the event an order belongs to, a plain ULID
     * (ADR-0014) with no foreign key — Commerce never joins Event tables
     * (ADR-0004). Set at placement when every registration line of the order
     * names one and the same event; null for product-only and multi-event
     * orders.
     *
     * Existing orders are filled by `commerce:backfill-order-events` after
     * the deploy (#450), not here: a data walk inside the migration holds the
     * deploy for as long as the orders table is large.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->ulid('event_id')->nullable()->after('settles_id');
            $table->index(['brand_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'event_id']);
            $table->dropColumn('event_id');
        });
    }
};
