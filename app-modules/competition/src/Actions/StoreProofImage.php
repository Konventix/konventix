<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Http\UploadedFile;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\GuardsSideMembership;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\ProtectedMedia;
use RuntimeException;

/**
 * A participant's proof image, on its way into Platform's protected media
 * (design §8.7, ADR-0035, ADR-0077, #322).
 *
 * The **door**, not the storage. Platform owns uploading and disks and every
 * other module references media by ULID; this Action authorises and then
 * hands the file to `ProtectedMedia` as `MediaAccess::Protected`. The item
 * lives under `{brand}/protected/{random}/…`, `/media/{id}` answers 404 for
 * it, `MediaLibrary` hands out no URL for it and the picker never lists it.
 * Nothing here writes a file, knows a disk or builds a path, and the row
 * carries a neutral `image.{ext}` rather than the client's file name.
 *
 * Who may **read** a proof is Competition's to decide, from its own tables:
 * `ProofReadController` (the roster of either side) and `DeskProofController`
 * (the desk), both through `Proofs\ProofReaders`.
 *
 * ## Why the policy is checked here and not only at submission
 *
 * `proof_media_id` is a ULID, so by the time `SubmitScoreEntry` or
 * `ReportMatchResult` could refuse a proof, the image is already stored. A
 * competition whose `proof_policy` is `none` — which is the column's default
 * — would otherwise accept the upload, then reject the participant's entire
 * score over the attachment, and leave an orphaned object behind on a disk
 * nobody is going to sweep. So the refusal happens before a byte is written.
 * The guards in the two submission Actions stay: they are the backstop for a
 * media ULID that arrived some other way.
 *
 * ## Who may
 *
 * Membership in the side, like every other participant action (§11): a proof
 * belongs to an entrant, and the people who may attach one are the people on
 * that entrant's roster. There is no capability — the desk does not upload.
 *
 * ADR-0015 step 4 (R23): `platform.authenticated`; `authorize()` holds §11's
 * rule — the user speaks only as themselves, for an entrant whose roster
 * they are on, on the brand host the match belongs to. The guards in
 * `handle()` (side of the match, mode, state, proof policy) keep their
 * German sentences.
 */
final class StoreProofImage implements AuthorizesRows, AuthorizingAction
{
    use ChecksParticipant;
    use GuardsSideMembership;
    use ReadsArguments;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $competition = $this->argument($arguments, 0, 'competition');
        $entrant = $this->argument($arguments, 1, 'entrant');

        return $competition instanceof Competition
            && $entrant instanceof Entrant
            && $entrant->brand_id === $competition->brand_id
            && $this->onRequestBrand($competition->brand_id)
            && $this->actsAsThemselves($actor, $this->argument($arguments, 3, 'uploadedByUserId'))
            && $this->onRosterOf($actor, $entrant);
    }

    /**
     * @return string the media ULID to store on the report or score entry
     */
    public function handle(
        Competition $competition,
        Entrant $entrant,
        UploadedFile $file,
        string $uploadedByUserId,
    ): string {
        if (! $competition->proof_policy->acceptsProof()) {
            throw ResultSubmissionException::takesNoProofs($competition->id);
        }

        // Over, or a team that no longer plays: nothing it uploads could be
        // attached to anything, and each call stores up to 8 MB and cuts
        // variants (final review, part 2, M3). A draft competition, or one of
        // a draft event, never reaches here: the controller 404s it.
        if (in_array($competition->status, [CompetitionStatus::Finished, CompetitionStatus::Cancelled], true)) {
            throw ResultSubmissionException::takesNoMoreProofs($competition->id, $competition->status->value);
        }

        if ($entrant->competition_id !== $competition->id || $entrant->brand_id !== $competition->brand_id) {
            throw new RuntimeException(sprintf(
                'Entrant [%s] does not belong to competition [%s].',
                $entrant->id,
                $competition->id,
            ));
        }

        if (! $entrant->isActive()) {
            throw ResultSubmissionException::noLongerScores($entrant->id, $entrant->state->value);
        }

        $this->guardIsOnTheRoster($entrant, $uploadedByUserId);

        // Platform's protected media, Platform's disk (ADR-0035, ADR-0077).
        // The brand is stated rather than resolved: a proof may be uploaded
        // from the brand site or, later, from the desk on the operator host
        // where no brand is in context (ADR-0029).
        return app(ProtectedMedia::class)->store(
            $competition->brand_id,
            $file,
            MediaAccess::Protected,
            $uploadedByUserId,
        );
    }
}
