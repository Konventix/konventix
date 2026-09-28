<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which deferred provider the payer chose (ADR-0071 point 3):
     * `bank_transfer` or `on_site`, learned from Commerce's
     * `OrderSettlementDeferred` / `OrderLineSettlementDeferred` — never
     * read from Commerce's tables (ADR-0004). Cleared on cancellation; left
     * standing on payment as the record of how the payer chose to pay.
     */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->string('settlement_deferred_via', 16)->nullable()->after('cart_hold_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropColumn('settlement_deferred_via');
        });
    }
};
