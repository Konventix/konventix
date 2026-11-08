<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a brand publishes the LAN Party Publishing Standard document
     * (D-PUB-02, #757) and the two community links the standard's
     * organisation carries. One row per brand at most; a brand without a row
     * has LPPS off, which is the default until somebody switches it on.
     */
    public function up(): void
    {
        Schema::create('lpps_brand_settings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('steam_group_url')->nullable();
            $table->string('discord_invite_url')->nullable();
            $table->timestamps();

            $table->unique('brand_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lpps_brand_settings');
    }
};
