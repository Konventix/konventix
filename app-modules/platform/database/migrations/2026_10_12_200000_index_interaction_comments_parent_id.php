<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `interaction_comments.parent_id` is a self foreign key Postgres does
     * not index by itself (0.24.0 Task 6 index review): a news page loads
     * its replies with `parent_id IN (...)`, and a deleted comment cascades
     * to its replies through the same column. The thread index has it in
     * fourth place, usable only with module and subject pinned. The table
     * grows with every comment.
     */
    public function up(): void
    {
        Schema::table('interaction_comments', function (Blueprint $table): void {
            $table->index('parent_id');
        });
    }

    public function down(): void
    {
        Schema::table('interaction_comments', function (Blueprint $table): void {
            $table->dropIndex(['parent_id']);
        });
    }
};
