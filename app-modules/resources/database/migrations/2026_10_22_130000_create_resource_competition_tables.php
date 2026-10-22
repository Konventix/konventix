<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Resources' copy of who plays where at an event (F3d, D-RES-05,
     * ADR-0004): the organiser's plan view labels an occupied seat with the
     * occupant's team and competition status, and this module may not read
     * Competition's tables. Two read models, projected from Competition's
     * contract events by `ProjectCompetition` and `ProjectCompetitionEntrant`
     * and nothing else.
     *
     * **The key is the foreign entity's own ULID** — the competition's, the
     * entry's — as for `resource_admissions`: one row per competition and per
     * entry, so the projection finds its row by the primary key alone and a
     * replayed or re-announced event can never insert a second one (the
     * F5c lesson, #589: never look a row up by more columns than its unique
     * key). `fact_at` is the instant of the last fact applied, whole seconds
     * like Competition's payloads; an older fact is dropped.
     *
     * `member_user_ids` is the entry's roster as the last fact told it, a
     * JSON list of account ULIDs (ADR-0014: plain values, no foreign key);
     * an event has a few hundred entries at most, so the plan view reads the
     * event's rows whole and matches the occupants in memory.
     */
    public function up(): void
    {
        Schema::create('resource_competitions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id');
            $table->string('name')->nullable();
            // Competition's `CompetitionStatus` value, as its lifecycle
            // events say it (signup opening and closing are not followed).
            $table->string('status', 32);
            $table->timestampTz('fact_at');
            $table->timestamps();

            $table->index(['brand_id', 'event_id']);
        });

        Schema::create('resource_competition_entrants', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('competition_id');
            $table->ulid('event_id');
            $table->ulid('team_id');
            $table->string('team_name')->nullable();
            // Competition's `EntrantState` value.
            $table->string('state', 32);
            $table->jsonb('member_user_ids');
            $table->timestampTz('fact_at');
            $table->timestamps();

            $table->index(['brand_id', 'event_id']);
            $table->index(['competition_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_competition_entrants');
        Schema::dropIfExists('resource_competitions');
    }
};
