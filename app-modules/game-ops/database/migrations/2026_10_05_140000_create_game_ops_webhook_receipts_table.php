<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Webhook events already processed (spec §8.1): the unique (`source`,
 * `event_id`) index is the dedupe. Not brand-scoped, since a delivery is
 * identified before any brand is known to the row, and not updated:
 * receipts are inserted once and pruned after seven days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_ops_webhook_receipts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('source', 16);
            $table->string('event_id', 32);
            $table->timestampTz('received_at');

            $table->unique(['source', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_webhook_receipts');
    }
};
