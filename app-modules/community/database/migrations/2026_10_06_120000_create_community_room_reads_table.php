<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec A7.1 (D-CHT-10): one row per person and room — the newest line they
 * have seen. A durable record of reading, not connection state, so ADR-0067
 * decision 3 (presence lives in Redis) does not apply. `user_id` is a plain
 * ULID (accounts are Identity's, ADR-0014) and indexed for GDPR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_room_reads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('room_id')->constrained('community_rooms')->cascadeOnDelete();
            $table->ulid('user_id')->index();
            $table->ulid('last_read_message_id');
            $table->timestampTz('updated_at')->nullable();

            $table->unique(['room_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('community_room_reads');
    }
};
