<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0071 point 5: an open Rechnung issued at placement for a bank
     * transfer carries the account the payer is to transfer to. It is part
     * of what the document says, so it is snapshotted with everything else
     * the document says (ADR-0031) — the brand editing its settlement row
     * later must not change a re-render. Null on every other invoice.
     */
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->json('payee_account')->nullable()->after('seller');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('payee_account');
        });
    }
};
