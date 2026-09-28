<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The day a bank transfer is due (ADR-0071 point 7): placement plus the
     * brand's window, written by `StartDeferredSettlement`. Null for an
     * on-site order and for every order that never chose a deferred
     * provider. A calendar date, shown and never enforced — past it the
     * order is "overdue", a computed state, and nothing cancels it.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->date('settlement_due_on')->nullable()->after('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('settlement_due_on');
        });
    }
};
