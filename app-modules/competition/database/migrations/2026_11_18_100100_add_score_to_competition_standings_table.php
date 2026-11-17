<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #793. `score`: a Swiss table's exact score. `points` is an integer, and a
 * drawn game or a half point for a missed round has nowhere to go in it, so
 * a chess table would have read 2 for 2.5. Null for every other format.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_standings', function (Blueprint $table): void {
            $table->decimal('score', 6, 1)->nullable()->after('points');
        });
    }

    public function down(): void
    {
        Schema::table('competition_standings', function (Blueprint $table): void {
            $table->dropColumn('score');
        });
    }
};
