<?php

declare(strict_types=1);

namespace Konventix\Competition\Proofs;

use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Platform\Media\UploadReferences;

/**
 * Tells Platform's unattached-upload sweep (#426) that a proof is carried:
 * Competition keeps the media ULID in `proof_media_id` columns, not in a
 * `MediaUsage` row, so without this the sweep would take every proof filed
 * longer ago than its grace period. A history entry's copy of the id counts
 * too: it is cheap to ask and a deleted proof cannot come back. Not gated by
 * the module switch: a reference is a reference.
 */
final class ProofUploadReferences implements UploadReferences
{
    public function __construct(private readonly ProofReferences $references) {}

    public function isReferenced(string $mediaId, string $brandId): bool
    {
        return $this->references->isReferenced($brandId, $mediaId)
            || MatchHistoryEntry::withoutBrandScope()->where('payload->proofMediaId', $mediaId)->exists();
    }
}
