<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Entrance PWA slice 3 (#328, spec §5.7).
     *
     * `operator_user_id` / `operator_label` say who operated the device when
     * a scan was made — the name tag (D-ENT-02): a crew member's user id, or
     * free text of at most 60 characters when the operator is not on the crew
     * list. A plain `ulid` with no foreign key (users belong to Identity,
     * ADR-0014), indexed because the GDPR export and erasure read by it.
     *
     * `door_checks` is the event-wide check list (D-ENT-05) on the event
     * profile: `[{key, label, scope}]`, at most ten, each key a ULID minted
     * when the check is created so an answer stays attributable after a
     * rename.
     *
     * Nullable, no backfill: every earlier row was scanned before name tags
     * existed, and an event without checks asks nothing.
     */
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table): void {
            $table->ulid('operator_user_id')->nullable()->after('actor_user_id')->index();
            $table->string('operator_label', 60)->nullable()->after('operator_user_id');
        });

        Schema::table('entrance_event_profiles', function (Blueprint $table): void {
            $table->json('door_checks')->nullable()->after('days');
        });
    }

    public function down(): void
    {
        Schema::table('entrance_event_profiles', function (Blueprint $table): void {
            $table->dropColumn('door_checks');
        });

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropIndex(['operator_user_id']);
            $table->dropColumn(['operator_user_id', 'operator_label']);
        });
    }
};
