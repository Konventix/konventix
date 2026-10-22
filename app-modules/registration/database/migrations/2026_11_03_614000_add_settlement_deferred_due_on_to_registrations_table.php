<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The calendar day a deferred bank transfer is due (ADR-0071 point 7),
     * learned from Commerce's `OrderSettlementDeferred.dueOn` /
     * `OrderLineSettlementDeferred.dueOn` beside `settlement_deferred_via` and
     * never read from Commerce's tables (ADR-0004). Kept because a
     * registration that waits for approval hears the deferral before it may
     * announce it (`RegistrationAwaitingDeferredSettlement`, announced on
     * approval), and the announcement carries the day (#614). Null for the
     * entrance, which has no deadline, and for a registration with no
     * deferral. Cleared on cancellation with `settlement_deferred_via`.
     */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->date('settlement_deferred_due_on')->nullable()->after('settlement_deferred_via');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropColumn('settlement_deferred_due_on');
        });
    }
};
