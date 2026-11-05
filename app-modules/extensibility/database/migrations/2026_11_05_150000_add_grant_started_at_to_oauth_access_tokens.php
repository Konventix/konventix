<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0096 review item 2, additive and nullable: when the person consented
     * to the grant an access token belongs to. Every refresh inherits it from
     * the token it replaces, so the absolute grant lifetime cannot be extended
     * by refreshing, and it survives the pruning of old token rows. NULL on
     * rows from before this migration: their `created_at` stands in.
     */
    public function up(): void
    {
        Schema::table('oauth_access_tokens', function (Blueprint $table): void {
            $table->timestamp('grant_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('oauth_access_tokens', function (Blueprint $table): void {
            $table->dropColumn('grant_started_at');
        });
    }
};
