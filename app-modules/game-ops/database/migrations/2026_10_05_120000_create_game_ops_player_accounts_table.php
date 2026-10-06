<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The provider account ids a handler needs (design §4.3). Operator-wide
 * like the accounts they describe (ADR-0016): no `brand_id`. `user_id` is
 * Identity's ULID, no foreign key (ADR-0014).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_ops_player_accounts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('user_id');
            $table->string('provider', 32);
            $table->string('provider_user_id', 64);
            $table->timestampTz('linked_at')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'provider']);
            $table->unique(['provider', 'provider_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_player_accounts');
    }
};
