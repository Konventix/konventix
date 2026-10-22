<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The receipt of one row-seat reminder (#614, D-RES-13, design §8): one
     * row per row claim, person and stage (`7d`, `1d`), written under the
     * claim's row lock **before** the mail is queued, so two overlapping runs
     * cannot both send it, and handed back (deleted) when the send threw, so
     * the next tick tries again. A refused send (the person has no address)
     * keeps its receipt: a reminder is a courtesy and is not retried into a
     * loop.
     *
     * `claim_id` and `user_id` are plain ULIDs (ADR-0014): the claim is this
     * module's, the person is Identity's. `sent_at` is what the organiser's
     * list shows as the last reminder. The row names a person and is
     * therefore exported and deleted with them (`ResourcesGdprHandler`).
     */
    public function up(): void
    {
        Schema::create('resource_row_reminders', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('claim_id');
            $table->ulid('user_id');
            $table->string('stage', 8);
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->unique(['claim_id', 'user_id', 'stage']);
            $table->index(['user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_row_reminders');
    }
};
