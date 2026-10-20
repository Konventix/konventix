<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The community activity card buckets a brand's lines by time (step-5 §6). */
    public function up(): void
    {
        Schema::table('community_messages', function (Blueprint $table): void {
            $table->index(['brand_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('community_messages', function (Blueprint $table): void {
            $table->dropIndex(['brand_id', 'created_at']);
        });
    }
};
