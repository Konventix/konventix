<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The revenue card buckets succeeded payments and credit notes by brand and time (step-5 §6). */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->index(['brand_id', 'status', 'received_at']);
        });

        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->index(['brand_id', 'issued_on']);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'status', 'received_at']);
        });

        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'issued_on']);
        });
    }
};
