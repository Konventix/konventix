<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Server commands per mode (#806, D-GOP-40): the console commands the
     * match handler runs on the game server for a match of this mode, e.g.
     * Wingman's `game_mode 2` and round format. Null means none, which is
     * what every existing mode gets: nothing changes until somebody fills it.
     */
    public function up(): void
    {
        Schema::table('game_ops_game_modes', function (Blueprint $table): void {
            $table->json('server_commands')->nullable()->after('lead_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('game_ops_game_modes', function (Blueprint $table): void {
            $table->dropColumn('server_commands');
        });
    }
};
