<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Minecraft chat plugin's credential (D-GOP-21, #760): the SHA-256 of
     * a per-server token the console generates and shows once, when it was
     * last rotated, and when the webhook last took a line in (the list's
     * "last line received at"). The token itself is never stored.
     */
    public function up(): void
    {
        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->string('chat_token_hash', 64)->nullable()->after('competition_id');
            $table->timestampTz('chat_token_rotated_at')->nullable()->after('chat_token_hash');
            $table->timestampTz('chat_last_line_at')->nullable()->after('chat_token_rotated_at');
        });
    }

    public function down(): void
    {
        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->dropColumn(['chat_token_hash', 'chat_token_rotated_at', 'chat_last_line_at']);
        });
    }
};
