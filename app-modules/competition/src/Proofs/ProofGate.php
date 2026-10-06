<?php

declare(strict_types=1);

namespace Konventix\Competition\Proofs;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\ProtectedMedia;
use Throwable;

/**
 * The competition's proof policy, applied once for both things that can carry
 * a proof (design §8.7): a head-to-head result report (§8.2) and a leaderboard
 * score entry (§8.3).
 *
 * One class rather than a guard in each Action, because §8.1's proof knob is
 * read in three places that must not drift: the upload door (`StoreProofImage`,
 * §8.7), the score-entry path (§8.3) and the match-report path (§8.2).
 *
 * **The upload door is the one that matters for `none`.** A `proof_media_id`
 * is a ULID, which means the file is already written by the time a submission
 * guard could refuse it: a participant would upload successfully and then have
 * their whole score rejected over an attachment, leaving an orphaned object
 * behind. So the policy is asked *before* a byte is stored, and the guards in
 * the two submission Actions stay as backstops for anything that reached them
 * another way.
 *
 * ## What this does not do
 *
 * It does not store the file. Proofs go through Platform's protected media
 * (ADR-0035, ADR-0077, #322) and `StoreProofImage` authorises and then hands
 * the file to `ProtectedMedia`. It does not decide who reads one either:
 * `Proofs\ProofReaders` answers that from this module's own tables, and the
 * two proof routes are the only readers.
 *
 * **A proof id must name the submitter's own fresh upload.** The id is
 * participant-supplied, and a ULID from anywhere in the deployment — another
 * brand's sponsor artwork, another team's proof — would otherwise be stored
 * and shown to the opposing side and the desk as this side's evidence.
 * `resolve()` refuses it, so the refusal rolls back the submission it came
 * with. Since #322 it must be the submitting user's own fresh protected
 * upload, not yet attached to any other report or score entry (`mayAttach()`).
 *
 * Usage references are recorded (ADR-0035) so the library knows a proof is
 * referenced. That write stays best effort: by the time it runs the id has
 * already been checked, and bookkeeping for the library's future cleanup is
 * not a reason to roll back a result somebody played for.
 */
final class ProofGate
{
    public function __construct(
        private readonly MediaLibrary $media,
        private readonly ProofReferences $references,
        private readonly ProtectedMedia $protectedMedia,
    ) {}

    /**
     * The proof media id that should be stored, given what was submitted.
     *
     * Three outcomes, and the policy decides which: the submitted id, `null`
     * where none was submitted and none is owed, or a refusal — a required
     * proof that is missing, a proof sent to a competition that takes none,
     * or an id that is not the submitting user's own fresh, protected,
     * unclaimed upload in `$brandId` (#322, `mayAttach()`).
     *
     * **The desk is exempt from the demand** (design §14, fix round). A
     * `required` policy is what participants owe; the desk has no upload
     * control of its own — a proof is the participants' to attach — so an
     * organizer entering a result without one is the designed path, not a gap. A
     * proof the desk does send is still checked like any other. The refusals speak the caller's language (ADR-0001):
     * English to the desk, German to a participant.
     *
     * Must be called inside a transaction: the advisory lock it takes for an
     * attached id is held to the transaction's end (`mayAttach()`).
     *
     * @param  string  $brandId  the brand the submission belongs to, from its parent row (ADR-0010)
     * @param  string  $field  the form field a refusal is attributed to
     * @param  bool  $asOrganizer  the desk's path: no proof is demanded, and refusals are English
     * @param  string|null  $actorUserId  the user submitting; a proof is taken only from the user who uploaded it (#322)
     * @param  MatchResultReport|ScoreEntry|null  $replacing  the row this submission overwrites, whose own proof may be sent again
     *
     * @throws ValidationException when a required proof is missing, an
     *                             unsolicited one is refused, or the id is not the
     *                             submitter's own fresh protected upload that no
     *                             other report or score entry carries
     */
    public function resolve(
        ?Competition $competition,
        string $brandId,
        ?string $proofMediaId,
        string $field = 'proofMediaId',
        bool $asOrganizer = false,
        ?string $actorUserId = null,
        MatchResultReport|ScoreEntry|null $replacing = null,
    ): ?string {
        // A competition that cannot be resolved is not a reason to refuse a
        // result: `Optional` is the reading that neither demands nor drops.
        $policy = $competition->proof_policy ?? ProofPolicy::Optional;

        if ($proofMediaId === null) {
            if ($policy->demandsProof() && ! $asOrganizer) {
                throw ValidationException::withMessages([
                    $field => __('This tournament needs a proof image with every result.'),
                ]);
            }

            return null;
        }

        if (! $policy->acceptsProof()) {
            throw ValidationException::withMessages([
                $field => $asOrganizer
                    ? __('This competition does not take proof images.')
                    : __('This tournament does not take proof images.'),
            ]);
        }

        // Unknown, foreign, somebody else's, claimed and not-a-proof are one
        // refusal: telling them apart would answer whether a ULID names a
        // brand's media, a gallery image or another team's proof (#322).
        if (! $this->mayAttach($proofMediaId, $brandId, $actorUserId, $replacing)) {
            throw ValidationException::withMessages([
                $field => $asOrganizer
                    ? __('That proof image is not one of this brand\'s media items.')
                    : __('This proof image is unknown. Please upload it again.'),
            ]);
        }

        return $proofMediaId;
    }

    /**
     * A proof is attached only by the person who uploaded it, only while it
     * is a fresh protected upload and only once (#322): the sides read what a
     * report references, so an id that could name another match's proof, a
     * gallery image or a library item would be a read of something that was
     * never theirs. The one row this submission replaces may keep its own
     * proof; every other report or score entry that carries the id rules it
     * out.
     *
     * Must be called inside a transaction (the lock is transaction-scoped).
     */
    private function mayAttach(string $mediaId, string $brandId, ?string $actorUserId, MatchResultReport|ScoreEntry|null $replacing): bool
    {
        if ($actorUserId === null) {
            return false;
        }

        // Check-then-attach is a race: two submissions by the same uploader
        // could both see a fresh upload and both attach it, giving two
        // matches one proof. The lock is held to the end of the caller's
        // transaction (both Actions resolve inside `DB::transaction()`), so
        // the second submission waits for the first's row and then sees it.
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['competition-proof:'.$mediaId]);

        return $this->protectedMedia->isUnclaimedUploadBy($mediaId, $brandId, $actorUserId, 'competition')
            && ! $this->references->isReferenced($brandId, $mediaId, $replacing);
    }

    /**
     * Record that a row of this module references a proof (ADR-0035).
     *
     * Best effort on purpose. The reference is bookkeeping for the library's
     * future cleanup, and neither an id that belongs to no brand nor a
     * library that throws is worth rolling back the result the participant
     * just reported — both are logged and the write stands.
     *
     * **In a savepoint of its own** (final review, part 2, M2; deferred
     * T5 M-4). The callers run this inside their `DB::transaction()`, and on
     * Postgres a failed statement aborts the whole transaction: without the
     * savepoint the catch below would swallow the error, and the caller's
     * next statement would fail with 25P02 and roll the result back as a 500
     * — the opposite of "the write stands". The nested `DB::transaction()`
     * rolls back to its savepoint before rethrowing, so the outer transaction
     * is still usable when the catch runs.
     */
    public function recordUsage(?string $proofMediaId, string $brandId, string $entityType, string $entityId): void
    {
        if ($proofMediaId === null) {
            return;
        }

        try {
            DB::transaction(function () use ($proofMediaId, $brandId, $entityType, $entityId): void {
                if (! $this->media->belongsToBrand($proofMediaId, $brandId)) {
                    Log::warning('A competition proof references media that is not this brand\'s.', [
                        'media_id' => $proofMediaId,
                        'brand_id' => $brandId,
                        'entity_type' => $entityType,
                        'entity_id' => $entityId,
                    ]);

                    return;
                }

                $this->media->recordUsage($proofMediaId, 'competition', $entityType, $entityId);
            });
        } catch (Throwable $exception) {
            Log::warning('A competition proof usage reference could not be recorded.', [
                'media_id' => $proofMediaId,
                'brand_id' => $brandId,
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
