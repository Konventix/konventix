<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * #743: the ledger of what a token has moved (or holds room for). One row per
 * (token, movement key), so a retried movement counts once. `status` is
 * `reserved` (checked, provider not yet answered), `confirmed` (moved) or
 * `released` (the provider definitely refused; counts for nothing).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_token_money_movements', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('api_token_id')->constrained('api_tokens')->cascadeOnDelete();
            $table->string('movement_key', 64);
            $table->string('action', 80);
            $table->string('subject_kind', 40);
            $table->string('subject_ref', 40);
            $table->ulid('brand_id')->nullable();
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3);
            $table->string('status', 12);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->unique(['api_token_id', 'movement_key']);
            $table->index(['api_token_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_token_money_movements');
    }
};
