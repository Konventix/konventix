<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When `MatchScheduled` last went out for a match, null when it never did
 * or was taken back since (GameOps design §9.2, D-GOP-11): `MatchCancelled`
 * retracts only what was announced.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_matches', function (Blueprint $table): void {
            $table->timestampTz('announced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('competition_matches', function (Blueprint $table): void {
            $table->dropColumn('announced_at');
        });
    }
};
