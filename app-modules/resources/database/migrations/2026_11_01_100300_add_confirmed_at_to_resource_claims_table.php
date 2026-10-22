<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a row claim's places became the registration's for good
     * (ADR-0090, design §6.4): `ConfirmRowClaim` sets it once the
     * registration's confirmation or its deferred settlement reached the
     * claim, whether or not a row could be confirmed or taken again. A row
     * claim with it set and no row (`unplaced`) is a paid or awaiting row
     * ticket without a row — the `resource_row_claims_without_row` gauge and
     * the `KonventixRowTicketWithoutRow` alert read exactly that, and the
     * organiser's list puts it first. Null on every single claim and on a row
     * claim still waiting for its payment.
     */
    public function up(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->timestamp('confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('resource_claims', function (Blueprint $table): void {
            $table->dropColumn('confirmed_at');
        });
    }
};
