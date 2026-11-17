<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A session keeps the engine it was set up for (A3, #781, MODEL-10): its
     * handler is resolved from this column, so a later engine change on the
     * game never reroutes a running match. Until now the handler followed the
     * game's current engine, so the backfill copies each game's engine: every
     * existing row means what it meant.
     *
     * The default `cs2` is only the net for the rollout: code from before this
     * column inserts sessions without it, and it only ever opened sessions for
     * `cs2` (a `manual` game gets none, D-GOP-28). New code always sets it.
     */
    public function up(): void
    {
        Schema::table('game_ops_match_sessions', function (Blueprint $table): void {
            $table->string('engine', 16)->default('cs2')->after('game_mode_id');
        });

        DB::table('game_ops_match_sessions')->update([
            'engine' => DB::raw('(select g.engine from game_ops_games g where g.id = game_ops_match_sessions.game_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('game_ops_match_sessions', function (Blueprint $table): void {
            $table->dropColumn('engine');
        });
    }
};
