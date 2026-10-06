<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sporting half of a video-game discipline (GameOps design §9.1,
 * D-GOP-08): which of the game's modes it is played in, and the maps the
 * veto runs over. Both null for every discipline without a GameOps mode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disciplines', function (Blueprint $table): void {
            $table->string('game_mode', 64)->nullable();
            $table->json('map_pool')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('disciplines', function (Blueprint $table): void {
            $table->dropColumn(['game_mode', 'map_pool']);
        });
    }
};
