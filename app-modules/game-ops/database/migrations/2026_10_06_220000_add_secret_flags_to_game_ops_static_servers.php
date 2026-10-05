<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Konventix\GameOps\Models\StaticServer;

return new class extends Migration
{
    /**
     * Whether each secret is set, kept beside the encrypted blob
     * (`StaticServer::booted()` writes them), so the console list and the
     * desk's picker say "set" without decrypting every row. Existing rows
     * are backfilled once, here, where decrypting them is the point.
     */
    public function up(): void
    {
        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->boolean('has_rcon_password')->default(false)->after('secrets');
            $table->boolean('has_server_password')->default(false)->after('has_rcon_password');
        });

        StaticServer::withoutBrandScope()->whereNotNull('secrets')->each(function (StaticServer $server): void {
            DB::table('game_ops_static_servers')->where('id', $server->getKey())->update([
                'has_rcon_password' => $server->hasSecret('rcon_password'),
                'has_server_password' => $server->hasSecret('server_password'),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('game_ops_static_servers', function (Blueprint $table): void {
            $table->dropColumn(['has_rcon_password', 'has_server_password']);
        });
    }
};
