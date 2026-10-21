<?php

declare(strict_types=1);

namespace Konventix\Competition\Gdpr;

use Carbon\CarbonInterface;
use Konventix\Competition\Board\BoardCache;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ParticipantProfile;

/**
 * What "forget this person" means everywhere in this module (#336), run by
 * the two paths that ever learn of an erasure: Identity's `UserAnonymized`
 * (`Listeners\ForgetAnonymizedParticipant`) and this module's own GDPR
 * handler (`Gdpr\CompetitionGdprHandler::delete()`). Extracted into one place
 * so the two cannot drift apart — a gap between them is exactly how an
 * erased person's name, eligibility or door presence came back on a replay
 * in the first place.
 *
 * Three things, none of them a delete:
 *
 * - The name read model becomes a **tombstone**: the row stays (existing
 *   memberships, interests and history keep something to join against) with
 *   `anonymized_at` set, which is what every projection in this module now
 *   checks before writing this id again (`ParticipantProfile::isErased()`).
 *   `updateOrCreate` rather than `update`: `UserAnonymized` can reach a
 *   person this module never projected a name for at all, and the tombstone
 *   must exist regardless — a guard that queries a row that was never
 *   written would refuse nobody.
 * - Eligibility (`competition_eligible_registrations.user_id`) is nulled,
 *   not deleted: the row stays so the registration keeps its place
 *   (D-CMP-05), and the person leaves it.
 * - Door presence (`competition_admission_presence.holder_user_id`) is
 *   nulled the same way: the scan is the *admission's* fact and must not
 *   move because somebody asked to be forgotten (design §13).
 *
 * Both `withoutBrandScope()`: this runs from a queue worker processing
 * Identity's anonymization job and from the compliance fan-out, neither of
 * which resolves an ambient brand (ADR-0010).
 *
 * A fourth thing, not a database write: the **cached board** (board design
 * §9.4) carries this person's display name in its lens and in any team or
 * opponent name it renders, for every event they hold a roster place in. It
 * is forgotten — all three box sizes, via `BoardCache::forget()` — last, after
 * the tombstone is written, so a rebuild in between cannot cache the old name
 * again (#375); the events are read first. The per-event gauge snapshot
 * (`BoardCache::gaugeKey()`) holds only slugs and counts, never a name, so it
 * needs no erasure (ruling P2).
 */
final class ForgetPerson
{
    public static function forever(string $userId, CarbonInterface $anonymizedAt): void
    {
        // The events whose boards name this person, read first: the writes
        // below do not change which teams they belong to, but the cache must
        // be forgotten last (below) and the roster is cheap to read once.
        $teamIds = CompetitionTeamMember::withoutBrandScope()->where('user_id', $userId)->pluck('competition_team_id');
        $eventIds = Competition::withoutBrandScope()
            ->whereIn('id', Entrant::withoutBrandScope()->whereIn('competition_team_id', $teamIds)->select('competition_id'))
            ->distinct()
            ->pluck('event_id');

        ParticipantProfile::query()->updateOrCreate(
            ['user_id' => $userId],
            [
                'display_name' => '—',
                'username' => null,
                'visibility' => 'internal',
                'anonymized_at' => $anonymizedAt,
            ],
        );

        EligibleRegistration::withoutBrandScope()
            ->where('user_id', $userId)
            ->update(['user_id' => null]);

        AdmissionPresence::withoutBrandScope()
            ->where('holder_user_id', $userId)
            ->update(['holder_user_id' => null]);

        AdmissionPresence::withoutBrandScope()
            ->where('buyer_user_id', $userId)
            ->update(['buyer_user_id' => null]);

        // After the tombstone (#375): a board rebuilt between the forget and
        // the write would read the old name and cache it for five minutes.
        foreach ($eventIds as $eventId) {
            app(BoardCache::class)->forget((string) $eventId);
        }
    }
}
