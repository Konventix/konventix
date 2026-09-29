<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A leaderboard stage is done when the organizer closes it (board design
 * §9.3, `CloseLeaderboardStage`). Null for every bracket stage, whose end
 * is its last settled match.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_stages', function (Blueprint $table): void {
            $table->timestampTz('closed_at')->nullable()->after('generated_at');
        });
    }

    public function down(): void
    {
        Schema::table('competition_stages', function (Blueprint $table): void {
            $table->dropColumn('closed_at');
        });
    }
};
