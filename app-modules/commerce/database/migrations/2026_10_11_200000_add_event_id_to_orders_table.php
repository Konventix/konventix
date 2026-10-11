<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Konventix\Commerce\Orders\OrderEventLink;

return new class extends Migration
{
    /** Page size of the key-ordered walk; lowered by the test. */
    public int $chunk = 500;

    /**
     * #359/#360 (ruling R3): the event an order belongs to, a plain ULID
     * (ADR-0014) with no foreign key — Commerce never joins Event tables
     * (ADR-0004). Set at placement when every registration line of the order
     * names one and the same event; null for product-only and multi-event
     * orders.
     *
     * Backfill from Commerce's own data only: the `event_id` inside each
     * registration order line's `binding_context` (ADR-0066 D-CPL-06). Order
     * lines placed before that column existed carry no bag, so those orders
     * stay null — there is no Registration/Event read here, by design. The
     * walk is key-ordered and idempotent (it only fills null columns).
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->ulid('event_id')->nullable()->after('settles_id');
            $table->index(['brand_id', 'event_id']);
        });

        DB::table('orders')
            ->whereNull('event_id')
            ->orderBy('id')
            ->select('id')
            ->chunkById($this->chunk, function ($orders): void {
                foreach ($orders as $order) {
                    $contexts = DB::table('order_lines')
                        ->where('order_id', $order->id)
                        ->where('settles_kind', 'registration')
                        ->pluck('binding_context')
                        ->map(fn (?string $json): ?array => $json === null ? null : json_decode($json, true))
                        ->all();

                    $eventId = $contexts === [] ? null : OrderEventLink::eventIdFor($contexts);

                    if ($eventId !== null) {
                        DB::table('orders')->where('id', $order->id)->update(['event_id' => $eventId]);
                    }
                }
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
