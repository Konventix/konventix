<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Results from the game server (0.21.0 spec A8): the mode on the
     * discipline (default) and the competition (override, null = follow),
     * the competition's confirm window, and game-server reports in
     * `match_result_reports` — no entrant, a source, the confirming slot
     * positions, and when the report went to the desk. One game-server
     * report per match, by a partial unique index (Postgres).
     *
     * Expand-only: every new column is nullable or defaulted, and the one
     * relaxed constraint (`entrant_id` nullable) is read the same by the
     * previous release, which only ever writes an entrant.
     */
    public function up(): void
    {
        Schema::table('disciplines', function (Blueprint $table): void {
            $table->string('game_server_results', 16)->default('automatic');
        });

        Schema::table('competitions', function (Blueprint $table): void {
            $table->string('game_server_results', 16)->nullable();
            $table->smallInteger('game_server_confirm_minutes')->default(10);
        });

        Schema::table('match_result_reports', function (Blueprint $table): void {
            $table->string('source', 16)->default('participant');
            $table->ulid('entrant_id')->nullable()->change();
            $table->json('confirmed_positions')->nullable();
            $table->timestampTz('escalated_at')->nullable();
        });

        DB::statement("CREATE UNIQUE INDEX match_result_reports_one_server_report ON match_result_reports (competition_match_id) WHERE source = 'game_server'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS match_result_reports_one_server_report');
        DB::table('match_result_reports')->where('source', 'game_server')->delete();

        Schema::table('match_result_reports', function (Blueprint $table): void {
            $table->dropColumn(['source', 'confirmed_positions', 'escalated_at']);
            $table->ulid('entrant_id')->nullable(false)->change();
        });

        Schema::table('competitions', function (Blueprint $table): void {
            $table->dropColumn(['game_server_results', 'game_server_confirm_minutes']);
        });

        Schema::table('disciplines', function (Blueprint $table): void {
            $table->dropColumn('game_server_results');
        });
    }
};
