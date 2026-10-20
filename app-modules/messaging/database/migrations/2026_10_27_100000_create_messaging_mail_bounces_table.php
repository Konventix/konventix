<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * #562 §6.1: one row per collected bounce, part of the delivery log
     * (12 months, D18). `message_id` is the delivery row without a foreign
     * key (retention prunes both independently); `address` is the delivery
     * row's `recipient_email` verbatim (D5); `bounce_key` is the sha256 of the
     * bounce's own Message-ID or raw source (D15). Raw sources are never
     * stored.
     */
    public function up(): void
    {
        Schema::create('messaging_mail_bounces', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('message_id')->index();
            $table->ulid('recipient_id')->nullable()->index();
            $table->string('address', 255);
            // hard | soft
            $table->string('kind', 16);
            $table->string('status_code', 16)->nullable();
            // dsn | heuristic
            $table->string('source', 16);
            $table->string('diagnostic', 500)->nullable();
            // operator | brand | manual — which configuration collected it
            $table->string('mailbox', 16);
            $table->char('bounce_key', 64)->unique();
            $table->ulid('suppression_id')->nullable()->index();
            $table->timestamp('received_at');
            $table->timestamps();

            $table->index(['brand_id', 'received_at']);
            $table->index(['brand_id', 'address', 'kind', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_mail_bounces');
    }
};
