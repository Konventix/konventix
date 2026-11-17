<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #793, D-CMP-64. `entry_rounds`: for a Swiss stage, the round each late
 * entrant first plays in, keyed by entrant id. The entrants the stage was
 * drawn with are not in it. A missed round (every round before that one)
 * is scored as the stage's `missed_round_points` and is not a bye.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_stages', function (Blueprint $table): void {
            $table->json('entry_rounds')->nullable()->after('drawn_entrant_ids');
        });
    }

    public function down(): void
    {
        Schema::table('competition_stages', function (Blueprint $table): void {
            $table->dropColumn('entry_rounds');
        });
    }
};
