<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The community activity card counts a brand's comments and reactions of one module by time (step-5 §6). */
    public function up(): void
    {
        foreach (['interaction_comments', 'interaction_reactions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->index(['brand_id', 'module', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['interaction_comments', 'interaction_reactions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['brand_id', 'module', 'created_at']);
            });
        }
    }
};
