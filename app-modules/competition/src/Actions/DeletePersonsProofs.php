<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Arr;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Proofs\ProofReferences;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Deletes the proof images a person filed — those on a result report they
 * reported and on a score entry they submitted — and nulls every reference
 * to them (design §13, #322, ruling: the proof is the uploader's personal
 * data, the score is the competition's history). The history row's own copy
 * of the id is scrubbed too, so no page links a proof that is gone.
 * Competition keeps no uploader on a proof: the filer is the uploader in
 * practice, because only the uploader is ever handed the media ULID and
 * `StoreProofImage` takes only roster members. Then the person's
 * never-attached uploads go as well (R-PF6): protected, uploaded by them,
 * claimed by no other module and carried by no report or score entry.
 *
 * Run by both paths that learn of an erasure, beside `ForgetPerson`: this
 * module's GDPR handler and Identity's `UserAnonymized` listener. It finds
 * the person's proofs through `reported_by_user_id` / `submitted_by_user_id`,
 * so it runs before anything nulls those columns; a run after they were
 * nulled finds nothing attached and only sweeps the loose uploads.
 *
 * A failed delete throws and the erasure is retried: the references are only
 * nulled after their object is gone, and `ProtectedMedia::delete()` on an
 * object that is already gone is a no-op, so a second run is safe.
 */
final class DeletePersonsProofs
{
    public static function forever(string $userId): void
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
            'competition',
            fn (string $mediaId, string $brandId): bool => $references->isReferenced($brandId, $mediaId),
        );
    }
}
