<?php

declare(strict_types=1);

namespace Konventix\Competition\Proofs;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Models\MediaItem;

/**
 * Who may open a proof image (design §8.7, #322).
 *
 * A proof is protected media: Platform serves it to nobody, and Competition
 * decides from its own tables. A media id is a proof of *this* competition
 * only when a report of one of its matches, or a score entry of one of its
 * stages, carries it — an id that merely exists in the brand's library is
 * not one. The rows that carry an id come from `ProofReferences`, the same
 * queries `ProofGate` refuses re-use with; this class only narrows them to
 * the competition. Every query escapes `BrandScope` and names the brand: the
 * desk asks on the operator host, where no brand resolves (ADR-0029).
 *
 * The participant rule is the one the match page already applies to the
 * history ("to the sides and the desk", §8.6): the roster of an entrant that
 * **currently** holds a slot of the report's match — either side, so each
 * team can read the claim it is asked to confirm or dispute. A side a
 * correction moved out of its slot loses access with it. A leaderboard
 * proof belongs to the entrant that filed the score.
 *
 * Every refusal is the caller's 404, and so is a proof whose stored type is
 * not an image: nothing else is ever served inline.
 */
final class ProofReaders
{
    /** Proofs show names and chat lines: private to the browser, never stored by a cache. */
    public const string CACHE = 'private, no-store';

    /**
     * The only types a proof is ever served as: what `StoreProofImage`
     * accepts. The route answers `ProtectedMedia::respond()` inline with the
     * stored type, so an item of any other type (text/html left over from an
     * old upload) must never reach it.
     *
     * @var list<string>
     */
    public const array IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    public function __construct(private readonly ProofReferences $references) {}

    public function isProofOf(Competition $competition, string $mediaId): bool
    {
        return $this->isImage($mediaId)
            && ($this->reportsOf($competition, $mediaId)->exists()
                || $this->entriesOf($competition, $mediaId)->exists());
    }

    public function mayRead(Competition $competition, string $mediaId, string $userId): bool
    {
        $mine = $this->entrantIdsOf($competition, $userId);

        if ($mine === [] || ! $this->isImage($mediaId)) {
            return false;
        }

        $onASideOfAReportedMatch = MatchSlot::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereIn('entrant_id', $mine)
            ->whereIn('competition_match_id', $this->reportsOf($competition, $mediaId)->select('competition_match_id'))
            ->exists();

        return $onASideOfAReportedMatch
            || $this->entriesOf($competition, $mediaId)->whereIn('entrant_id', $mine)->exists();
    }

    private function isImage(string $mediaId): bool
    {
        return in_array(
            MediaItem::withoutBrandScope()->whereKey($mediaId)->value('mime_type'),
            self::IMAGE_TYPES,
            true,
        );
    }

    /**
     * @return Builder<MatchResultReport>
     */
    private function reportsOf(Competition $competition, string $mediaId): Builder
    {
        return $this->references->reports($competition->brand_id, $mediaId)
            ->whereIn('competition_match_id', CompetitionMatch::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->id)
                ->select('id'));
    }

    /**
     * @return Builder<ScoreEntry>
     */
    private function entriesOf(Competition $competition, string $mediaId): Builder
    {
        return $this->references->entries($competition->brand_id, $mediaId)
            ->whereIn('stage_id', Stage::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('competition_id', $competition->id)
                ->select('id'));
    }

    /**
     * The competition's entrants whose team the user is on.
     *
     * @return list<string>
     */
    private function entrantIdsOf(Competition $competition, string $userId): array
    {
        return array_values(Entrant::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->id)
            ->whereIn('competition_team_id', CompetitionTeamMember::withoutBrandScope()
                ->where('brand_id', $competition->brand_id)
                ->where('user_id', $userId)
                ->select('competition_team_id'))
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
