<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Connect (#655, D-BDG-04/05): one row per pair of accounts and brand,
     * whoever asked first. The row is a small state machine (`status`), not a
     * log: a declined or withdrawn request that is asked again moves the same
     * row back to `pending`, so the pair can never hold two live connections.
     * The unique index is on the unordered pair (`LEAST`/`GREATEST`), because
     * A asking B and B asking A are the same relationship.
     *
     * `event_id` is the event both shared when the request was accepted
     * (`Connections\ContactEvent`), null when there was none. `blocked_by_user_id`
     * is set only for `blocked`: the person who ignores the other. Accounts are
     * Identity's, so the user columns are plain ULIDs without a foreign key
     * (ADR-0014).
     */
    public function up(): void
    {
        Schema::create('community_profile_connections', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('requester_id');
            $table->ulid('addressee_id');
            $table->ulid('event_id')->nullable();
            $table->string('status', 16);
            $table->ulid('blocked_by_user_id')->nullable();
            $table->timestampTz('requested_at');
            $table->timestampTz('responded_at')->nullable();
            $table->timestamps();

            $table->index(['brand_id', 'requester_id', 'status']);
            $table->index(['brand_id', 'addressee_id', 'status']);
            $table->index('event_id');
        });

        DB::statement('create unique index community_profile_connections_pair_unique on community_profile_connections (brand_id, least(requester_id, addressee_id), greatest(requester_id, addressee_id))');
    }

    public function down(): void
    {
        Schema::dropIfExists('community_profile_connections');
    }
};
