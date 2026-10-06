<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A brand's catalogue of hand-run servers (spec B12): the desk picks one
     * when it attaches a manual server instead of typing the details for
     * every match. `game_id` null means "any game"; it is NO ACTION like the
     * sessions' game reference, so a game a server names cannot vanish under
     * it. `secrets` holds `rcon_password` and `server_password`, encrypted
     * (`encrypted:array`), write-only in the console. The name is unique per
     * brand.
     */
    public function up(): void
    {
        Schema::create('game_ops_static_servers', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('game_id')->nullable()->constrained('game_ops_games')->noActionOnDelete();
            $table->string('name', 80);
            $table->string('host');
            $table->unsignedInteger('port');
            $table->unsignedInteger('tv_port')->nullable();
            $table->text('secrets')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->string('notes', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['brand_id', 'name']);
            $table->index(['brand_id', 'is_enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_static_servers');
    }
};
