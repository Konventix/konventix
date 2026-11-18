<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a page carries the interactions section (likes, reports and
     * comments, ADR-0076) under its blocks. Off for every existing page: a
     * page opens a discussion only when its editors say so (#802).
     */
    public function up(): void
    {
        Schema::table('static_pages', function (Blueprint $table): void {
            $table->boolean('comments_enabled')->default(false)->after('visibility');
        });
    }

    public function down(): void
    {
        Schema::table('static_pages', function (Blueprint $table): void {
            $table->dropColumn('comments_enabled');
        });
    }
};
