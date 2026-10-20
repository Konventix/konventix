<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The new-members card buckets a brand's memberships by first visit (step-5 §6). */
    public function up(): void
    {
        Schema::table('brand_memberships', function (Blueprint $table): void {
            $table->index(['brand_id', 'first_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::table('brand_memberships', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'first_seen_at']);
        });
    }
};
