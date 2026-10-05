<?php

declare(strict_types=1);

namespace Konventix\Competition\Proofs;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;

/**
 * Which of this module's rows reference a proof media item (#322).
 *
 * The one place that answers "is this media id referenced by a report or a
 * score entry": `ProofGate` asks it before it takes an id (an id carried by
 * another row is refused) and `ProofReaders` asks it to find the rows a reader
 * may see the proof of. Two copies of the pair of queries would drift, and
 * the gate's refusal and the reader's grant must describe the same rows.
 */
final class ProofReferences
{
    /**
     * @return Builder<MatchResultReport>
     */
    public function reports(string $brandId, string $mediaId): Builder
    {
        return MatchResultReport::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('proof_media_id', $mediaId);
    }

    /**
     * @return Builder<ScoreEntry>
     */
    public function entries(string $brandId, string $mediaId): Builder
    {
        return ScoreEntry::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('proof_media_id', $mediaId);
    }

    /**
     * Whether any report or score entry carries the item, leaving out the one
     * row a submission is about to overwrite (it may keep its own proof).
     */
    public function isReferenced(string $brandId, string $mediaId, MatchResultReport|ScoreEntry|null $except = null): bool
    {
        $reports = $this->reports($brandId, $mediaId);
        $entries = $this->entries($brandId, $mediaId);

        if ($except instanceof MatchResultReport) {
            $reports->whereKeyNot($except->getKey());
        }

        if ($except instanceof ScoreEntry) {
            $entries->whereKeyNot($except->getKey());
        }

        return $reports->exists() || $entries->exists();
    }
}
