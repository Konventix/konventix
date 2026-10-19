<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Competition forgets an erased person for good (#336).
 *
 * Before this, `CompetitionGdprHandler::delete()` deleted the row outright —
 * and Registration's `registration:announce-standing` and Admission's
 * `admission:announce-ownership` backfills, which restate a registrant or a
 * holder by ULID for people this module never heard of yet, recreated it on
 * their next run: an erased person's name came back into every roster and
 * public page they had ever appeared on.
 *
 * The fix is a tombstone, not a second deletion path. `anonymized_at` set
 * marks the row as belonging to somebody this module must never project
 * again (`ParticipantProfile::isErased()`); every projection that writes a
 * `user_id`/`holder_user_id` checks it first (`Listeners\ProjectAdmissionPresence`,
 * `Projections\ProjectEligibleRegistration`, `Listeners\ProjectParticipantProfile`)
 * and refuses.
 *
 * `username` becomes nullable in the same migration: the tombstone writes it
 * `null` (`Listeners\ForgetAnonymizedParticipant`), the same way Identity's
 * own account row loses it on erasure. `display_name` needs no such change —
 * the tombstone writes the dash (`'—'`) every other "nobody's here yet"
 * fallback in this module already renders (`ParticipantProfile::displayNamesFor()`),
 * so the column's `NOT NULL` stays exactly as useful as it always was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('competition_participant_profiles', function (Blueprint $table): void {
            $table->timestamp('anonymized_at')->nullable()->after('visibility');
            $table->string('username')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('competition_participant_profiles')->whereNull('username')->update(['username' => '']);

        Schema::table('competition_participant_profiles', function (Blueprint $table): void {
            $table->string('username')->nullable(false)->change();
            $table->dropColumn('anonymized_at');
        });
    }
};
