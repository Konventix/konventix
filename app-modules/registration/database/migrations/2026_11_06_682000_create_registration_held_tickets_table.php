<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registration's read model of the live tickets behind its registrations
     * (#682, ADR-0064 amendment, ADR-0004): one row per `issued` or
     * `assigned` admission of a registration, with the person named on it
     * (null while nobody is). "Who is coming" counts and names holders, and
     * Admission's tables are not Registration's to join, so the fact arrives
     * on Admission's events. Revoked and expired admissions have no row, and
     * crew admissions (no registration) are never projected.
     *
     * The key is the admission's own ULID, so a replay converges on one row.
     * The one-off backfill reads `admissions` here, in the migration, as
     * ADR-0064's `visibility` column read `events`: without it the public
     * count would fall to zero on deploy until `admission:announce-ownership`
     * was run.
     */
    public function up(): void
    {
        Schema::create('registration_held_tickets', function (Blueprint $table): void {
            $table->ulid('admission_id')->primary();
            $table->foreignUlid('brand_id')->constrained()->cascadeOnDelete();

            // Foreign entities carried in the event payload: plain ULIDs, no FK (ADR-0014).
            $table->ulid('event_id');
            $table->ulid('registration_id');
            $table->ulid('holder_user_id')->nullable();

            $table->timestamps();

            $table->index(['event_id', 'holder_user_id']);
            $table->index('registration_id');
            $table->index('holder_user_id');
        });

        if (Schema::hasTable('admissions')) {
            DB::statement(<<<'SQL'
                insert into registration_held_tickets
                    (admission_id, brand_id, event_id, registration_id, holder_user_id, created_at, updated_at)
                select id, brand_id, event_id, registration_id, holder_user_id, now(), now()
                from admissions
                where registration_id is not null
                  and state in ('issued', 'assigned')
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_held_tickets');
    }
};
