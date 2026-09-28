<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which accounts belong to which brand, with the per-brand avatar
     * (design §3.1) — projected from Identity's
     * `BrandMembershipProfileUpdated`. `user_id` is another module's key:
     * plain ULID, no FK (ADR-0014).
     */
    public function up(): void
    {
        Schema::create('staffer_memberships', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('user_id');
            $table->string('avatar_url', 2048)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['brand_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staffer_memberships');
    }
};
