<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #743: what a token may move in money per rolling 24 hours, in cents.
 * Default 0: every existing token, and every new one, moves no money until a
 * person sets a limit in the console.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->unsignedBigInteger('money_limit_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->dropColumn('money_limit_cents');
        });
    }
};
