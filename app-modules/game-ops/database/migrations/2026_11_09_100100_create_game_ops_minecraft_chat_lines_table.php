<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The console's copy of a Minecraft server's chat (D-GOP-21, #760): what
     * players said (`in`) and what the desk answered (`out`). The text is
     * encrypted at rest (the model's `encrypted` cast, hence `text` and not a
     * bounded string) and no user id is kept: the plugin sends the in-game
     * name only, and nothing links it to an account. Pruned after
     * `game-ops.minecraft_chat.retention_days`. `hidden_at` is the console's
     * moderation: a hidden line stays for the count but shows no text.
     */
    public function up(): void
    {
        Schema::create('game_ops_minecraft_chat_lines', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('static_server_id')->constrained('game_ops_static_servers')->cascadeOnDelete();
            $table->string('direction', 3);
            $table->timestampTz('said_at', 6);
            $table->string('player_name', 64);
            $table->text('text');
            $table->timestampTz('hidden_at')->nullable();
            $table->timestampsTz();

            $table->index(['static_server_id', 'said_at']);
            $table->index('said_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_minecraft_chat_lines');
    }
};
