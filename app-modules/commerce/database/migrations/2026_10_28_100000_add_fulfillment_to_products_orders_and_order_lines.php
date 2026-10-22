<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F5b (D-COM-21, D-COM-24, D-COM-28, ADR-0087): the shop's fulfillment
     * model.
     *
     * - `products.fulfillment_type` — how the goods reach the buyer
     *   (`none` | `pickup_at_event` | `pickup` | `shipping`). Not nullable:
     *   every product that exists today is `none`, which is what it was.
     * - `orders.fulfillment_type` — the one type of the order, `none`
     *   included (D-COM-21); `orders.admission_id` — the ticket the buyer
     *   held at checkout for a `pickup_at_event` order (`TicketHolding`,
     *   ADR-0085), a plain ULID with no foreign key (ADR-0014). Shown as a
     *   hint at the handover (D-COM-23), never locked.
     * - `order_lines.fulfillment_status` (`paid` → `prepared` →
     *   `handed_over`, D-COM-24), `handed_over_quantity` for a partial
     *   handover, and the two moments. Null on every line that has nothing
     *   to hand over.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('fulfillment_type', 24)->default('none');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('fulfillment_type', 24)->default('none');
            $table->ulid('admission_id')->nullable();
            $table->index(['brand_id', 'fulfillment_type', 'event_id']);
        });

        Schema::table('order_lines', function (Blueprint $table): void {
            $table->string('fulfillment_status', 16)->nullable();
            $table->unsignedInteger('handed_over_quantity')->default(0);
            $table->timestamp('prepared_at')->nullable();
            $table->timestamp('handed_over_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $table): void {
            $table->dropColumn(['fulfillment_status', 'handed_over_quantity', 'prepared_at', 'handed_over_at']);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'fulfillment_type', 'event_id']);
            $table->dropColumn(['fulfillment_type', 'admission_id']);
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('fulfillment_type');
        });
    }
};
