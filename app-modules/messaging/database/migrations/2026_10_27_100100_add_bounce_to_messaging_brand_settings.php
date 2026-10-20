<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #562 D9: a brand's own bounce mailbox, next to its own transport and
     * encrypted the same way (`encrypted:array`, so `text`). Null = none; it
     * applies only while `transport` is set (D10).
     */
    public function up(): void
    {
        Schema::table('messaging_brand_settings', function (Blueprint $table): void {
            $table->text('bounce')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messaging_brand_settings', function (Blueprint $table): void {
            $table->dropColumn('bounce');
        });
    }
};
