<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ticket locks (D-ADM-08, ADR-0085): another module's record rests on
     * this admission staying with its holder — a competition entry, a pickup
     * order — and while a row exists here the holder cannot change.
     *
     * Rows are set and removed only by Admission's own listeners, on the
     * Platform request events the origin module dispatches; a revocation
     * removes them too. A row is the lock, so releasing deletes it — the
     * history is in the `AdmissionLocked` / `AdmissionUnlocked` events.
     *
     * `origin_module` and `reference_id` name the record in the origin's own
     * terms (a ULID, no FK — another module, ADR-0014); `label` is how the
     * origin worded it for people, stored as given so the refusal can name
     * what holds the ticket without asking the origin module at read time.
     */
    public function up(): void
    {
        Schema::create('admission_locks', function (Blueprint $table): void {
            // ULID primary key — ADR-0014.
            $table->ulid('id')->primary();

            // Brand-owned — ADR-0010. Copied from the admission, never from
            // ambient context: the request may arrive on the admin host.
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();

            // Same module — real FK allowed (ADR-0014).
            $table->foreignUlid('admission_id')->constrained()->cascadeOnDelete();

            $table->string('origin_module', 64);
            $table->string('reason', 64);

            // Another module's record — plain ULID, no FK (ADR-0014).
            $table->ulid('reference_id');

            $table->string('label', 160);

            $table->timestamp('created_at')->nullable();

            // One lock per admission, origin and record: a repeated request
            // is the same lock, not a second one.
            $table->unique(['admission_id', 'origin_module', 'reference_id']);

            // Release by reference (`AdmissionLockReleased` without an
            // admission id frees every ticket a team entry locked).
            $table->index(['brand_id', 'origin_module', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_locks');
    }
};
