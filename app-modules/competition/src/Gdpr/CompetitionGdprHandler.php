<?php

declare(strict_types=1);

namespace Konventix\Competition\Gdpr;

use Illuminate\Support\Arr;
use Konventix\Competition\Actions\ForgetPerson;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\LinkedIdentity;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Models\PlayCall;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Proofs\ProofReferences;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Competition's contribution to GDPR export and deletion (design §13).
 *
 * The export shows everything this module holds that a person did or said:
 * which teams they played in and in what role, which competitions they put
 * their name down for (with their note), which provider accounts this module
 * knows they have linked, the result reports they filed for their side, the
 * score entries they submitted, verified or rejected, and every row of a
 * match's history that names them as the actor. Proofs are exported as the
 * media ULID; the image is Platform's and its handler's (ADR-0035).
 *
 * Seven things **are** scrubbed on deletion. Two of them hold something other
 * than ULIDs: the `ParticipantProfile` row, which carries a display name and
 * a username, and the interested-list rows, whose free-text note the person
 * wrote themselves and which are public on the competition page.
 *
 * **The `ParticipantProfile` row is tombstoned, not deleted** (#336, amending
 * this docblock's earlier wording): it stays with `anonymized_at` set,
 * `display_name` becomes the dash every other "nobody's here yet" fallback in
 * this module already renders, and `username` goes null. A delete let
 * Registration's `registration:announce-standing` and Admission's
 * `admission:announce-ownership` — both backfills that restate a person by
 * ULID for a row this module may never have projected a name for —
 * recreate the row on their next run, bringing an erased person's name back
 * into every roster and public page they had ever appeared on.
 * `ParticipantProfile::isErased()` is what every writer of a `user_id` or
 * `holder_user_id` in this module now checks first, and `Actions\ForgetPerson`
 * is the one place that both this method and `Listeners\ForgetAnonymizedParticipant`
 * — Identity's `UserAnonymized`, the second way this module learns of an
 * erasure — call to do it, so the two cannot drift apart.
 *
 * The third is `competition_admission_presence.holder_user_id`, which is a
 * user ULID — the one place this module records that a named person was
 * physically at a door at a time. The row survives and the person leaves it,
 * which is the shape Admission's own tombstone has and the shape Resources
 * already uses for the same column (`ResourcesGdprHandler`, #292 §10): the
 * scan is the *admission's* fact and the count of who came through the
 * entrance must not move because somebody asked to be forgotten. Export is
 * not owed for it — it is a projection of facts Admission's own handler
 * exports, and §13's list of what this module exports does not name it.
 *
 * The fourth, the **results trail**, is scrubbed the same way: every user
 * ULID on a score entry (`submitted_by_user_id`, `verified_by_user_id`,
 * `rejected_by_user_id`), on a side's result report (`reported_by_user_id`)
 * and on a match-history row (`actor_user_id`) is nulled, and every row
 * stays. A score and a report are the competition's history — the entrant
 * they belong to is a team, not the person — while *who typed it* is the
 * person, and is forgotten. Nulling rather than a tombstone ULID follows
 * Registration's `EntryConditionAssertion` (`subject_user_id`,
 * `decided_by_user_id`) and Resources' `created_by` / `holder_id`: this repo
 * forgets an author on a row that must survive by nulling the reference, and
 * the columns are nullable for exactly that reason.
 *
 * The fifth is the **linked-account read model**
 * (`competition_linked_identities`, design §5.6). It records which provider
 * accounts the person has linked, and it is exported and deleted outright.
 * It is a projection of Identity's data that no finished competition depends
 * on, so nothing needs to survive the person.
 *
 * The sixth is the **eligibility read model**
 * (`competition_eligible_registrations.user_id`, D-CMP-05), which ties the
 * person to a registration at an event. It is nulled and the row stays, as
 * Resources does for its own registration projection. Registration's handler
 * deals with the registration itself.
 *
 * **The proof an erased person filed is deleted, not nulled** (#322): the
 * image — a screenshot that may carry names and chat lines — is deleted
 * through `ProtectedMedia::delete()` and every reference to it is nulled, the
 * history row's copy included. The report's scores and the score entry's
 * value stay (design §14). So does a proof they uploaded and never attached:
 * `ProtectedMedia::deleteUnclaimedUploadsBy()` removes those too, leaving what
 * a report or entry of anybody's still carries (R-PF6).
 *
 * What erasure does **not** reach is free text. A dispute reason, a
 * resolution note, a correction note or a score entry's note keeps its words
 * once its author is nulled. The text is competition history and is no
 * longer attributable, except where it names its own author ("Tom here, we
 * won 2:0"). That residual is recorded in the design's §14.
 *
 * `competition_event_summaries` (an event's slug, name, state and zone) and
 * the bracket tables hold no person at all, and are not touched.
 *
 * Nothing else is. Results, standings and team membership are a public record
 * of a competition that took place — removing a player from a finished
 * bracket would falsify the tournament rather than protect them, and a
 * membership row is a pair of ULIDs whose name now renders from Identity's
 * tombstone through the projection above.
 *
 * **Captaincy is the one thing a membership loses.** The row stays, but an
 * erased captain can no longer check the team in, withdraw it or renew its
 * invite code, and those are captain-only. So erasure hands the captaincy to
 * the longest-standing remaining member — `MaintainsTeamRoster`'s rule for a
 * captain who leaves — and a team with nobody else is left without a captain,
 * for the desk to step in (design §14, controller ruling on final review
 * part 4, I3).
 */
final class CompetitionGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'competition';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        $subjectId = $subject->userId;

        return [
            'team_memberships' => CompetitionTeamMember::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (CompetitionTeamMember $member): array => [
                    'competition_team_id' => $member->competition_team_id,
                    'role' => $member->role->value,
                    'joined_at' => $member->created_at?->toIso8601String(),
                ])
                ->all(),
            'interests' => CompetitionInterest::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (CompetitionInterest $interest): array => [
                    'competition_id' => $interest->competition_id,
                    'note' => $interest->note,
                    'registered_at' => $interest->created_at?->toIso8601String(),
                ])
                ->all(),
            'linked_accounts' => LinkedIdentity::query()
                ->where('user_id', $subjectId)
                ->orderBy('provider')
                ->get()
                ->map(fn (LinkedIdentity $identity): array => [
                    'provider' => $identity->provider,
                    'linked_at' => $identity->linked_at->toIso8601String(),
                ])
                ->all(),
            'result_reports' => MatchResultReport::withoutBrandScope()
                ->where('reported_by_user_id', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (MatchResultReport $report): array => [
                    'competition_match_id' => $report->competition_match_id,
                    'entrant_id' => $report->entrant_id,
                    'scores' => $report->normalisedScores(),
                    'proof_media_id' => $report->proof_media_id,
                    'reported_at' => $report->created_at?->toIso8601String(),
                ])
                ->all(),
            'score_entries' => ScoreEntry::withoutBrandScope()
                ->where(fn ($query) => $query
                    ->where('submitted_by_user_id', $subjectId)
                    ->orWhere('verified_by_user_id', $subjectId)
                    ->orWhere('rejected_by_user_id', $subjectId))
                ->orderBy('created_at')
                ->get()
                ->map(fn (ScoreEntry $entry): array => [
                    'stage_id' => $entry->stage_id,
                    'entrant_id' => $entry->entrant_id,
                    'heat' => $entry->heat,
                    'value' => (float) $entry->value,
                    // The submitter's own words, and only theirs: a subject
                    // who verified or rejected the entry gets no copy of
                    // another person's note (final review, part 2, M1).
                    'note' => $entry->submitted_by_user_id === $subjectId ? $entry->note : null,
                    'proof_media_id' => $entry->proof_media_id,
                    // Which of the three the person was: an organizer can
                    // be the one who submitted, verified and rejected.
                    'submitted' => $entry->submitted_by_user_id === $subjectId,
                    'verified' => $entry->verified_by_user_id === $subjectId,
                    'rejected' => $entry->rejected_by_user_id === $subjectId,
                    'rejection_note' => $entry->rejected_by_user_id === $subjectId ? $entry->rejection_note : null,
                    'submitted_at' => $entry->created_at?->toIso8601String(),
                ])
                ->all(),
            'match_history' => MatchHistoryEntry::withoutBrandScope()
                ->where('actor_user_id', $subjectId)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->map(fn (MatchHistoryEntry $entry): array => [
                    'competition_match_id' => $entry->competition_match_id,
                    'kind' => $entry->kind->value,
                    'payload' => $entry->payload,
                    'at' => $entry->created_at?->toIso8601String(),
                ])
                ->all(),
            'play_calls' => PlayCall::withoutBrandScope()
                ->where('issued_by', $subjectId)
                ->orderBy('issued_at')
                ->get()
                ->map(fn (PlayCall $call): array => [
                    'stage_id' => $call->stage_id,
                    'round' => $call->round,
                    'issued_at' => $call->issued_at->toIso8601String(),
                ])
                ->all(),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        // The name read model becomes a tombstone rather than a delete
        // (#336) — see the class docblock for why, and `Actions\ForgetPerson`
        // for the eligibility and door-presence statements this also runs,
        // shared with `Listeners\ForgetAnonymizedParticipant` so the two
        // paths that forget a person cannot drift apart.
        ForgetPerson::forever($subject->userId, now());

        // The proof objects first: the references that say whose they are
        // are nulled further down.
        $this->deleteProofsOf($subject->userId);

        $this->handOverCaptaincy($subject->userId);

        CompetitionInterest::withoutBrandScope()
            ->where('user_id', $subject->userId)
            ->delete();

        // Which provider accounts they linked (design §5.6): a projection of
        // Identity's data with no history to keep.
        LinkedIdentity::query()
            ->where('user_id', $subject->userId)
            ->delete();

        // The results trail: the rows are the competition's history, the
        // person who submitted, verified, rejected, reported or acted on
        // them is not (see the class docblock). One update per column, so a
        // row where the person held two roles — the desk verifying its own
        // entry — loses both references. Idempotent: a second run matches
        // nothing.
        foreach (['submitted_by_user_id', 'verified_by_user_id', 'rejected_by_user_id'] as $column) {
            ScoreEntry::withoutBrandScope()
                ->where($column, $subject->userId)
                ->update([$column => null]);
        }

        MatchResultReport::withoutBrandScope()
            ->where('reported_by_user_id', $subject->userId)
            ->update(['reported_by_user_id' => null]);

        MatchHistoryEntry::withoutBrandScope()
            ->where('actor_user_id', $subject->userId)
            ->update(['actor_user_id' => null]);

        // The board's calls to play (board design §9.4): the call stays, the
        // person who issued it does not.
        PlayCall::withoutBrandScope()
            ->where('issued_by', $subject->userId)
            ->update(['issued_by' => null]);
    }

    /**
     * Deletes the proof images the person filed — those on a result report
     * they reported and on a score entry they submitted — and nulls every
     * reference to them (design §13, #322, Ruling: the proof is the
     * uploader's personal data, the score is the competition's history).
     * The history row's own copy of the id is scrubbed too, so no page links
     * a proof that is gone. Competition keeps no uploader on a proof: the
     * filer is the uploader in practice, because only the uploader is ever
     * handed the media ULID and `StoreProofImage` takes only roster members.
     * Then the person's never-attached uploads go as well (R-PF6): protected,
     * uploaded by them, claimed by no other module and carried by no report
     * or score entry.
     *
     * A failed delete throws and the erasure is retried: the references are
     * only nulled after their object is gone, and `ProtectedMedia::delete()`
     * on an object that is already gone is a no-op, so a second run is safe.
     */
    private function deleteProofsOf(string $userId): void
    {
        $media = app(ProtectedMedia::class);

        $mediaIds = MatchResultReport::withoutBrandScope()
            ->where('reported_by_user_id', $userId)
            ->whereNotNull('proof_media_id')
            ->pluck('proof_media_id')
            ->merge(ScoreEntry::withoutBrandScope()
                ->where('submitted_by_user_id', $userId)
                ->whereNotNull('proof_media_id')
                ->pluck('proof_media_id'))
            ->unique()
            ->values();

        foreach ($mediaIds as $mediaId) {
            $media->delete((string) $mediaId);

            MatchResultReport::withoutBrandScope()->where('proof_media_id', $mediaId)->update(['proof_media_id' => null]);
            ScoreEntry::withoutBrandScope()->where('proof_media_id', $mediaId)->update(['proof_media_id' => null]);

            MatchHistoryEntry::withoutBrandScope()
                ->where('payload->proofMediaId', $mediaId)
                ->get()
                ->each(fn (MatchHistoryEntry $entry) => $entry
                    ->forceFill(['payload' => Arr::except($entry->payload, 'proofMediaId')])
                    ->save());
        }

        $references = new ProofReferences;

        $media->deleteUnclaimedUploadsBy(
            $userId,
            $this->module(),
            fn (string $mediaId, string $brandId): bool => $references->isReferenced($brandId, $mediaId),
        );
    }

    /**
     * Every team the person captains passes to its longest-standing other
     * member who has not been erased (`created_at`, then `id`, the order
     * `rotateCaptaincy()` uses); with nobody left, the team keeps no
     * captain. Idempotent: a second
     * run finds the person captaining nothing.
     */
    private function handOverCaptaincy(string $userId): void
    {
        $captaincies = CompetitionTeamMember::withoutBrandScope()
            ->where('user_id', $userId)
            ->where('role', TeamRole::Captain->value)
            ->get();

        foreach ($captaincies as $captaincy) {
            $captaincy->forceFill(['role' => TeamRole::Member])->save();

            // Never to a member erased earlier: since #336 their profile is
            // a tombstone rather than a deleted row, so the successor query
            // excludes it by `anonymized_at` explicitly — a plain "the
            // profile exists" check stopped meaning "was never erased" the
            // moment erasure stopped deleting the row (fix wave A round 2,
            // M-e, amended for #336).
            /** @var CompetitionTeamMember|null $successor */
            $successor = CompetitionTeamMember::withoutBrandScope()
                ->where('competition_team_id', $captaincy->competition_team_id)
                ->where('user_id', '!=', $userId)
                ->whereIn('user_id', ParticipantProfile::query()->whereNull('anonymized_at')->select('user_id'))
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            $successor?->forceFill(['role' => TeamRole::Captain])->save();
        }
    }
}
