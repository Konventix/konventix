<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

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

        // Raw rows, not the model: the model's casts are today's code, and a
        // blob that no longer decrypts (a rotated key, truncated data) must
        // leave the flags false, not fail the deploy.
        DB::table('game_ops_static_servers')->whereNotNull('secrets')->orderBy('id')->each(function (object $row): void {
            try {
                $secrets = json_decode(Crypt::decryptString((string) $row->secrets), true);
            } catch (Throwable) {
                Log::warning('A static server\'s secrets could not be read; its secret flags stay false.', ['static_server_id' => $row->id]);

                return;
            }

            $secrets = is_array($secrets) ? $secrets : [];

            DB::table('game_ops_static_servers')->where('id', $row->id)->update([
                'has_rcon_password' => is_string($secrets['rcon_password'] ?? null) && $secrets['rcon_password'] !== '',
                'has_server_password' => is_string($secrets['server_password'] ?? null) && $secrets['server_password'] !== '',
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
