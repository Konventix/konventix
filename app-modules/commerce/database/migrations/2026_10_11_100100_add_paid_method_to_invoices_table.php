<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #359: the payment snapshot a paid invoice carries (ADR-0048) also
     * names the method a person booked (`PaymentMethod` value), frozen when
     * the invoice is marked paid like `paid_via` and `paid_provider`. Null
     * for PSP payments and every invoice that predates the column.
     */
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->string('paid_method', 16)->nullable()->after('paid_provider');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('paid_method');
        });
    }
};
