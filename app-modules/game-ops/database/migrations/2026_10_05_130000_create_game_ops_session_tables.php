<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Match sessions and their deployments (spec §4.4, §4.5).
     *
     * A session is the handler-side lifecycle of one Competition match,
     * keyed by `competition_match_id`: a plain ULID with no foreign key
     * (ADR-0012, ADR-0014), unique, so a replayed or concurrent
     * `MatchScheduled` can never make two. It snapshots what the event said
     * (`sides`, `best_of`, `map_pool`, `scheduled_at`) because GameOps may
     * not ask Competition later.
     *
     * `allocation_failures` counts the allocation retries of the current
     * provisioning cycle (D-GOP-02: two, then the desk); `failed_at` starts
     * the reclaim clock for a never-live failed session (spec §6.6).
     *
     * `game_id`/`game_mode_id` are NO ACTION, not RESTRICT: both block a direct
     * delete of a game or mode a session uses, but RESTRICT checks at once and
     * Postgres cascades a brand's rows in an arbitrary order, so deleting a
     * brand could fail while its games go before its sessions.
     *
     * A deployment is one server a session used. `lease_id` is unique: the
     * provider derives it from our idempotency key, so the same id twice is a
     * bug. `manual_secrets` holds a hand-entered server's RCON and join
     * password, encrypted, and is wiped on release; Spawnpoint's credentials
     * are never stored.
     */
    public function up(): void
    {
        Schema::create('game_ops_match_sessions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('competition_match_id')->unique();
            $table->ulid('competition_id');
            $table->ulid('event_id')->index();
            $table->foreignUlid('game_id')->constrained('game_ops_games')->noActionOnDelete();
            $table->foreignUlid('game_mode_id')->constrained('game_ops_game_modes')->noActionOnDelete();
            $table->string('state', 16);
            $table->timestampTz('scheduled_at');
            $table->unsignedSmallInteger('best_of')->default(1);
            $table->json('map_pool');
            $table->json('sides');
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedSmallInteger('allocation_failures')->default(0);
            $table->string('handler_match_id')->nullable();
            $table->string('webhook_token_hash', 64)->nullable();
            $table->string('failure_reason', 32)->nullable();
            $table->string('failure_detail')->nullable();
            $table->boolean('allow_missing_accounts')->default(false);
            $table->unsignedSmallInteger('handler_misses')->default(0);
            $table->timestampTz('last_handler_seen_at')->nullable();
            $table->timestampTz('unhealthy_since')->nullable();
            $table->timestampTz('live_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->json('result')->nullable();
            $table->timestampsTz();

            $table->index(['state', 'scheduled_at']);
            $table->index(['brand_id', 'state']);
        });

        Schema::create('game_ops_deployments', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('match_session_id')->constrained('game_ops_match_sessions')->cascadeOnDelete();
            $table->string('provider', 16);
            $table->unsignedSmallInteger('attempt');
            $table->string('lease_id', 32)->nullable()->unique();
            $table->string('state', 16);
            $table->string('host')->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->unsignedInteger('tv_port')->nullable();
            $table->text('manual_secrets')->nullable();
            $table->timestampTz('allocated_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('released_at')->nullable();
            $table->string('failure_detail')->nullable();
            $table->timestampsTz();

            $table->index(['match_session_id', 'created_at']);
            $table->index(['state', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_ops_deployments');
        Schema::dropIfExists('game_ops_match_sessions');
    }
};
