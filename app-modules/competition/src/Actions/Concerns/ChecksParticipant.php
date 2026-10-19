<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Brands\BrandContext;

/**
 * The participant half of ADR-0015 for Competition (step 4, R23): who may
 * speak for a team or a side is membership (design §11), never a capability.
 * Each `authorize()` short-circuits a system actor itself, then combines
 * these predicates. Every read escapes `BrandScope` and names the row's own
 * brand; whether the request may act for that brand at all is
 * `onRequestBrand()` — a participant acts on the brand host the row belongs
 * to, and nowhere else (the admin host and a queue resolve no brand).
 */
trait ChecksParticipant
{
    /** A person acts only as themselves; a system actor for anybody. */
    private function actsAsThemselves(Actor $actor, mixed $userId): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        return $actor->type === ActorType::User && is_string($userId) && $userId === $actor->id;
    }

    /** The row belongs to the brand this request runs on. */
    private function onRequestBrand(string $brandId): bool
    {
        $ambient = app(BrandContext::class)->id();

        return $ambient !== null && $ambient === $brandId;
    }

    private function onTeam(Actor $actor, CompetitionTeam $team): bool
    {
        return $actor->type === ActorType::User && $team->hasMember($actor->id);
    }

    private function captainOf(Actor $actor, CompetitionTeam $team): bool
    {
        return $actor->type === ActorType::User && $team->isCaptain($actor->id);
    }

    private function teamOfEntrant(Entrant $entrant): ?CompetitionTeam
    {
        /** @var CompetitionTeam|null */
        return CompetitionTeam::withoutBrandScope()
            ->where('brand_id', $entrant->brand_id)
            ->whereKey($entrant->competition_team_id)
            ->first();
    }

    /** On the roster of the team behind the entrant (design §11). */
    private function onRosterOf(Actor $actor, Entrant $entrant): bool
    {
        return $actor->type === ActorType::User && CompetitionTeamMember::withoutBrandScope()
            ->where('brand_id', $entrant->brand_id)
            ->where('competition_team_id', $entrant->competition_team_id)
            ->where('user_id', $actor->id)
            ->exists();
    }

    /**
     * On the roster of an entrant in one of the match's slots, whatever its
     * state — `TournamentPages::ownSide()`'s rule, which the match page's
     * writes always used.
     */
    private function playsIn(Actor $actor, CompetitionMatch $match): bool
    {
        if ($actor->type !== ActorType::User) {
            return false;
        }

        return Entrant::withoutBrandScope()
            ->where('brand_id', $match->brand_id)
            ->whereIn('id', MatchSlot::withoutBrandScope()
                ->where('brand_id', $match->brand_id)
                ->where('competition_match_id', $match->id)
                ->whereNotNull('entrant_id')
                ->select('entrant_id'))
            ->whereIn('competition_team_id', CompetitionTeamMember::withoutBrandScope()
                ->where('brand_id', $match->brand_id)
                ->where('user_id', $actor->id)
                ->select('competition_team_id'))
            ->exists();
    }
}
