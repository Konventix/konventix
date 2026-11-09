<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A catalogue server gets a kind (D-GOP-18, #760): every existing row is a
     * CS2 server, so the default is `cs2`. A Minecraft server also has an RCON
     * port (its password stays in `secrets`). `is_visible` is the "visible to
     * players" switch: off means the server is console-only even when it is
     * assigned to an event. `competition_id` is the competition whose chat
     * room the server's chat will use (D-GOP-22): a plain ULID, no foreign
     * key, because Competition owns that table (ADR-0004, ADR-0014).
     */
    public function up(): void
    {
        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->string('kind', 32)->default('cs2')->after('name');
            $table->unsignedInteger('rcon_port')->nullable()->after('tv_port');
            $table->boolean('is_visible')->default(false)->after('is_enabled');
            $table->ulid('competition_id')->nullable()->after('is_visible');
        });
    }

    public function down(): void
    {
        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'rcon_port', 'is_visible', 'competition_id']);
        });
    }
};
