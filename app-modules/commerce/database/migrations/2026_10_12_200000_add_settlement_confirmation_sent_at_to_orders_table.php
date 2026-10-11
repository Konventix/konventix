<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #373: when the "how to pay" confirmation of the order's current
     * deferred start went out. A redelivered queue job or a late-sealed
     * invoice archive checks it, so the payer never gets the same
     * confirmation twice; a new deferred start clears it again.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('settlement_confirmation_sent_at')->nullable()->after('settlement_reminded_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('settlement_confirmation_sent_at');
        });
    }
};
