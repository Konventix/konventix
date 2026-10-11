<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The winner the game server named, kept on its report (#429): a tied
     * score line with a named winner (a knockout map decided by a round
     * count the score does not carry) can then be settled by the desk or by
     * both sides' confirmation. Nullable; reports filed before this column
     * keep reading the winner from their `server_result_pending` entry.
     */
    public function up(): void
    {
        Schema::table('match_result_reports', function (Blueprint $table): void {
            $table->ulid('winner_entrant_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('match_result_reports', function (Blueprint $table): void {
            $table->dropColumn('winner_entrant_id');
        });
    }
};
