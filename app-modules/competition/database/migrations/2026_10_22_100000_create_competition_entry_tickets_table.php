<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ticket each player of a live entry stands on (D-CMP-39, D-CMP-48,
 * ADR-0085): one row per person and live entry, naming the admission
 * Competition asked Admission to lock for it. It is Competition's own record
 * of what it locked, so a member leaving releases exactly their lock and the
 * reaction to `AdmissionUnlocked` finds the person behind an admission
 * without reading Admission's tables (ADR-0004).
 *
 * - `admission_id` is a plain ULID (Admission owns admissions, ADR-0014),
 *   nullable only for a row the backfill wrote for a member who holds no
 *   valid ticket.
 * - **Unique on (competition, person)**: one live entry per person per
 *   competition (D-CMP-48) as a database guarantee. The roster Actions
 *   refuse a second entry by reading first; two joins of one person to two
 *   teams of one competition in the same instant both pass that read, and
 *   this index lets only one of them commit.
 * - The entrant and the competition cascade: the rows mean nothing without
 *   them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competition_entry_tickets', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('competition_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('entrant_id')->constrained()->cascadeOnDelete();

            // Identity owns users, Admission owns admissions — plain ULIDs,
            // no foreign key (ADR-0014).
            $table->ulid('user_id');
            $table->ulid('admission_id')->nullable();

            $table->timestamps();

            $table->unique(['competition_id', 'user_id'], 'competition_entry_tickets_one_per_person');
            $table->index(['entrant_id', 'user_id']);
            $table->index('admission_id');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competition_entry_tickets');
    }
};
