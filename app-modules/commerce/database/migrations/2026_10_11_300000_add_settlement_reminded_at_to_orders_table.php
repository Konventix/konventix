<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #359: when an operator last sent the payer a payment reminder for a
     * bank-transfer order — the console refuses a second one on the same
     * calendar day (brand timezone). Never set by a schedule.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->timestamp('settlement_reminded_at')->nullable()->after('settlement_due_on');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('settlement_reminded_at');
        });
    }
};
