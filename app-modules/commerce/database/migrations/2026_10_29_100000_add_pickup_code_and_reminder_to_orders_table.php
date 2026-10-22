<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F5c (D-COM-22, D-COM-32, ADR-0087 point 5): the pickup code and the
     * day-before reminder's stamp, both on the order.
     *
     * - `orders.pickup_code` — the opaque `XXXX-XXXX` code of a paid pickup
     *   order (`pickup_at_event` or `pickup`), drawn when the order is paid
     *   and never before. Unique per brand (the draw checks first, the index
     *   is the last word for a race); null on every order that has nothing
     *   to collect and on a pickup order that is not paid yet. Postgres
     *   treats nulls as distinct in a unique index, which is what we want.
     * - `orders.pickup_reminder_sent_at` — when the reminder of the day
     *   before the event went out; once set, no sweep sends another.
     *
     * Orders that were paid as pickup orders before this migration (F5b is
     * only on develop and dev) get their code here, so the order page and the
     * lookup never meet a paid pickup order without one.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('pickup_code', 9)->nullable();
            $table->timestamp('pickup_reminder_sent_at')->nullable();
            $table->unique(['brand_id', 'pickup_code']);
        });

        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

        $paidPickups = DB::table('orders')
            ->where('status', 'paid')
            ->whereIn('fulfillment_type', ['pickup_at_event', 'pickup'])
            ->whereNull('pickup_code')
            ->lazyById();

        foreach ($paidPickups as $order) {
            do {
                $code = '';

                for ($i = 0; $i < 8; $i++) {
                    $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
                    $code .= $i === 3 ? '-' : '';
                }
            } while (DB::table('orders')->where('brand_id', $order->brand_id)->where('pickup_code', $code)->exists());

            DB::table('orders')->where('id', $order->id)->update(['pickup_code' => $code]);
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['brand_id', 'pickup_code']);
            $table->dropColumn(['pickup_code', 'pickup_reminder_sent_at']);
        });
    }
};
