<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The crew list of an event (#661): who belongs to the crew, and which team
     * they are in and what they do there.
     *
     * `crew_members` is the authority on "is this person crew of this event"
     * (D-CRW-02): a row is either put there by hand or follows an active shift
     * assignment, and the matrix needs no union of two sources. Admission
     * reacts to the row appearing and disappearing, never reads it (ADR-0004).
     *
     * `crew_team_memberships` is the matrix cell: person x team, with the
     * function as free text (D-CRW-04). It grants nothing.
     *
     * Additive only. `user_id` is Identity's, so no FK (ADR-0014).
     */
    public function up(): void
    {
        Schema::create('crew_members', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->ulid('event_id');
            $table->ulid('user_id');

            // True when a person added them. A person who is only here through
            // shifts drops off the list when their last assignment ends.
            $table->boolean('added_manually')->default(false);
            $table->ulid('added_by_user_id')->nullable();

            $table->timestamps();

            $table->unique(['brand_id', 'event_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('crew_team_memberships', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('crew_member_id')->constrained('crew_members')->cascadeOnDelete();
            $table->foreignUlid('team_id')->constrained()->cascadeOnDelete();

            // Free text: "Leitung", "Vertreter", "Mitglied" are suggestions, not
            // a vocabulary, and nothing reads it for a decision.
            $table->string('function', 60)->nullable();

            // True while the cell exists only because a shift of the team put
            // the person there; editing the cell makes it the lead's own.
            $table->boolean('from_shift')->default(false);

            $table->timestamps();

            $table->unique(['crew_member_id', 'team_id']);
            $table->index('team_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crew_team_memberships');
        Schema::dropIfExists('crew_members');
    }
};
