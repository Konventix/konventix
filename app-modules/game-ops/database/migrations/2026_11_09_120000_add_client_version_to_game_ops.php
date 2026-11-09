<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The client version players need (D-GOP-26, #760). A game stores one
     * version, or null for "latest" (the default and a choice of its own). A
     * server stores an override: `client_version_mode` is `game` (like its
     * game, what every existing row means), `latest` or `specific`, and
     * `client_version` holds the text only for `specific`.
     */
    public function up(): void
    {
        Schema::table('game_ops_games', function (Blueprint $table): void {
            $table->string('client_version', 32)->nullable()->after('engine');
        });

        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->string('client_version_mode', 16)->default('game')->after('competition_id');
            $table->string('client_version', 32)->nullable()->after('client_version_mode');
        });
    }

    public function down(): void
    {
        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->dropColumn(['client_version_mode', 'client_version']);
        });

        Schema::table('game_ops_games', function (Blueprint $table): void {
            $table->dropColumn('client_version');
        });
    }
};
