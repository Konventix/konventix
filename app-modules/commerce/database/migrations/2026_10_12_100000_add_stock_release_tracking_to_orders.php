<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #190: cancelling a paid order never gives product stock back by
     * itself. `order_lines.stock_released` counts the units an operator
     * explicitly put back (so two refunds cannot release one line twice),
     * and `orders.stock_note` is the line the unpaid-reversal sweep leaves
     * for the operator who has to check what was already handed out.
     */
    public function up(): void
    {
        Schema::table('order_lines', function (Blueprint $table): void {
            $table->unsignedInteger('stock_released')->default(0);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('stock_note', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $table): void {
            $table->dropColumn('stock_released');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('stock_note');
        });
    }
};
