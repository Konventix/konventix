<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #749: what a refund keyed by a reduction asked of the provider, for the
 * reductions no token's money ledger covers (a person in the console, the
 * system). One row per (brand, attempt key). `asked`: the provider was or may
 * have been asked and the outcome is not recorded; it blocks asking again.
 * `paid`: a person looked and the money did move. A refused attempt, or one a
 * person found unpaid, has no row. Nothing reads this table unless
 * `commerce.refunds.guard_unkeyed_reductions` is on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refund_attempts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('brand_id');
            $table->ulid('order_id');
            $table->string('attempt_key', 120);
            $table->string('status', 12);
            $table->timestamps();

            $table->unique(['brand_id', 'attempt_key']);
            $table->index(['order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_attempts');
    }
};
