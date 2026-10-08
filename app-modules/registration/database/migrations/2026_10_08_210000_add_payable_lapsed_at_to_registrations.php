<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `payable_lapsed_at`: Registration's one record that the payable of a
     * confirmed registration lapsed unpaid (ADR-0081) — its cart line
     * expired, or its legacy direct order's payment window ran out. The
     * registration stays confirmed; the column is what an operator and the
     * registrant's page read. A new cart line for the registration clears it.
     */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->timestamp('payable_lapsed_at')->nullable()->after('cart_hold_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table): void {
            $table->dropColumn('payable_lapsed_at');
        });
    }
};
