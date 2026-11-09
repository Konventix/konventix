<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CS2 catalogue servers get the Minecraft servers' chat page (D-GOP-27,
     * #760). Additive only, and no row of the existing chat table changes
     * meaning: its two new columns default to what every existing line is
     * (a plain server line, not team chat). The table keeps its historical
     * name `game_ops_minecraft_chat_lines`; it now holds the chat of every
     * kind of catalogue server (a rename is not additive and moves nothing).
     *
     * On the server: `is_fun_server` is the "Server chat (fun server)"
     * switch (off by default: nothing changes for any existing server), and
     * `chat_log_secret` the per-server secret in the HTTP log address URL
     * that Konventix registers on it over RCON. The hash in `chat_token_hash`
     * is what the webhook compares; the secret itself is kept (encrypted)
     * because the address must be registered again after a server restart,
     * which needs the whole URL. `chat_log_registered_at` is when the
     * address was last confirmed on the server.
     */
    public function up(): void
    {
        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->boolean('is_fun_server')->default(false)->after('is_visible');
            $table->text('chat_log_secret')->nullable()->after('chat_last_line_at');
            $table->timestampTz('chat_log_registered_at')->nullable()->after('chat_log_secret');
        });

        Schema::table('game_ops_minecraft_chat_lines', function (Blueprint $table): void {
            // `server` (said on the server outside a match, or on Minecraft)
            // or `match` (said in a match played on the server, read from
            // what TMT2 delivers).
            $table->string('source', 8)->default('server')->after('direction');
            $table->boolean('is_team')->default(false)->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('game_ops_minecraft_chat_lines', function (Blueprint $table): void {
            $table->dropColumn(['source', 'is_team']);
        });

        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->dropColumn(['is_fun_server', 'chat_log_secret', 'chat_log_registered_at']);
        });
    }
};
