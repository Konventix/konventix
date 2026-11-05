<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #678: `konventix:reconcile` finds the orders behind a registration
     * through its cart lines (`settles_kind = registration`, `settles_ref`),
     * a batch of registration ids at a time. Without an index that is a scan of
     * every order line per batch; with it, each batch is a handful of index
     * probes. Additive: the column has been there since the carts, and nothing
     * else reads by it today.
     */
    public function up(): void
    {
        Schema::table('order_lines', function (Blueprint $table): void {
            $table->index('settles_ref', 'order_lines_settles_ref_index');
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $table): void {
            $table->dropIndex('order_lines_settles_ref_index');
        });
    }
};
