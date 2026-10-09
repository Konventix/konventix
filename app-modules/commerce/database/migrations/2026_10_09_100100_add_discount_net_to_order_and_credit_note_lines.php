<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0079 (D-CPN-09): a coupon is a line allowance. `unit_amount_net`
     * stays the list price, `discount_net` is what the coupons took off the
     * line, and `line_net = round(unit_amount_net × quantity) − discount_net`
     * is what was charged — so every existing reader of `line_net`,
     * `line_tax` and `line_gross` (VAT breakdown, Stripe line items,
     * bookkeeping) stays right without knowing coupons exist.
     *
     * `credit_note_lines.discount_net` is the credited units' share of it
     * (Task 7). Default 0: every existing row is undiscounted, and no
     * backfill is needed.
     */
    public function up(): void
    {
        Schema::table('order_lines', function (Blueprint $table): void {
            $table->decimal('discount_net', 10, 2)->default(0)->after('unit_amount_net');
        });

        Schema::table('credit_note_lines', function (Blueprint $table): void {
            $table->decimal('discount_net', 10, 2)->default(0)->after('unit_amount_net');
        });
    }

    public function down(): void
    {
        Schema::table('credit_note_lines', function (Blueprint $table): void {
            $table->dropColumn('discount_net');
        });

        Schema::table('order_lines', function (Blueprint $table): void {
            $table->dropColumn('discount_net');
        });
    }
};
