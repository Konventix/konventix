<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a deferred provider's row needs beyond a label (ADR-0071 point 6):
     * the brand's bank details for `bank_transfer`, an optional sentence for
     * the payer for `on_site`. Plain JSON, not encrypted — an IBAN is printed
     * on every invoice. Each provider's shape is one Data object
     * (`BankTransferDetailsData`, `OnSiteDetailsData`); every other provider
     * leaves it null.
     */
    public function up(): void
    {
        Schema::table('settlement_accounts', function (Blueprint $table): void {
            $table->json('details')->nullable()->after('credentials');
        });
    }

    public function down(): void
    {
        Schema::table('settlement_accounts', function (Blueprint $table): void {
            $table->dropColumn('details');
        });
    }
};
