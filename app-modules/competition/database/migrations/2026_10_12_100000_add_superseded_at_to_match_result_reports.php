<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A game-server report a side's own report replaced is kept, not deleted
     * (#429): `superseded_at` marks it, so the desk's dispute card can still
     * show what the server said. Only one live (not superseded) game-server
     * report per match, so the partial unique index now covers the live ones.
     *
     * Expand-only: the column is nullable, and the previous release, which
     * deletes instead, never writes it.
     */
    public function up(): void
    {
        // ADD COLUMN takes an ACCESS EXCLUSIVE lock: brief once granted, but
        // it queues behind every open transaction on the table, and every
        // read and write queues behind it. Give up after 5 s rather than
        // stall the site; the migrate Job fails and can be re-run. LOCAL to
        // this migration's own transaction, so nothing else inherits it.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SET LOCAL lock_timeout = '5s'");
        }

        Schema::table('match_result_reports', function (Blueprint $table): void {
            $table->timestampTz('superseded_at')->nullable();
        });

        DB::statement('DROP INDEX IF EXISTS match_result_reports_one_server_report');
        DB::statement("CREATE UNIQUE INDEX match_result_reports_one_server_report ON match_result_reports (competition_match_id) WHERE source = 'game_server' AND superseded_at IS NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS match_result_reports_one_server_report');
        DB::table('match_result_reports')->where('source', 'game_server')->whereNotNull('superseded_at')->delete();
        DB::statement("CREATE UNIQUE INDEX match_result_reports_one_server_report ON match_result_reports (competition_match_id) WHERE source = 'game_server'");

        Schema::table('match_result_reports', function (Blueprint $table): void {
            $table->dropColumn('superseded_at');
        });
    }
};
