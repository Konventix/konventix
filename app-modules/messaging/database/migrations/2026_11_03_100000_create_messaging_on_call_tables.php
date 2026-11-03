<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The on-call roster (#649 AP6, D-NTF-10/-11): one plan per operator,
     * without areas.
     *
     * `messaging_on_call_slots` is the weekly pattern, one row per person and
     * slot: an ISO weekday (1 = Monday), a start and an end as wall-clock
     * times in the roster's zone. An end at or before the start runs past
     * midnight into the next day. `messaging_on_call_overrides` are the
     * exceptions (swap, holiday, event weekend): instants in UTC; inside its
     * range an override replaces the pattern, and a row without a `user_id`
     * is an explicit gap, nobody on call.
     *
     * `operator_id` and `user_id` are plain ULIDs without a foreign key: the
     * operator and the account belong to other modules (ADR-0014). Additive.
     */
    public function up(): void
    {
        Schema::create('messaging_on_call_slots', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('operator_id');
            $table->unsignedSmallInteger('weekday');
            $table->time('starts_at_time');
            $table->time('ends_at_time');
            $table->ulid('user_id');
            $table->timestamps();

            $table->index(['operator_id', 'weekday']);
            $table->index('user_id');
        });

        Schema::create('messaging_on_call_overrides', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('operator_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            // Null: nobody is on call in this range.
            $table->ulid('user_id')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['operator_id', 'ends_at']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('messaging_on_call_overrides');
        Schema::dropIfExists('messaging_on_call_slots');
    }
};
