<?php

declare(strict_types=1);

namespace Konventix\Competition\Pages;

use Konventix\Competition\Data\CompetitionSlotData;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * The "where do the players sit" slot on a match page (#815). Competition
 * declares it and decides who sees it — a member of either side, never a
 * bystander — and hands whoever fills it (Resources' seat plan link) the
 * event and the handles of everybody on both rosters. Handles only, the ones
 * the match's team pages show anyway (ADR-0065): no user id leaves the
 * module, and what a handle may light up on a plan is the plan's own rule
 * (ADR-0089), decided where the plan is drawn.
 */
final class MatchSeatsSlot
{
    public const string SLOT = 'competition.match.seats';

    /**
     * @return list<CompetitionSlotData>
     */
    public function forMatch(CompetitionMatch $match, string $eventId, bool $viewerOnASide): array
    {
        if (! $viewerOnASide) {
            return [];
        }

        return CompetitionSlotData::ofEntries(app(SlotRegistry::class)->for(self::SLOT, [
            'eventId' => $eventId,
            'handles' => $this->handlesOf($match),
        ]));
    }

    /**
     * The handles of the people on the match's sides, in a stable order; a
     * person without one, or erased, has none to give.
     *
     * @return list<string>
     */
    private function handlesOf(CompetitionMatch $match): array
    {
        $entrantIds = MatchSlot::withoutBrandScope()
            ->where('competition_match_id', $match->id)
            ->whereNotNull('entrant_id')
            ->pluck('entrant_id')
            ->all();

        $userIds = [];

        foreach (Entrant::withoutBrandScope()->whereIn('id', $entrantIds)->get() as $entrant) {
            array_push($userIds, ...$entrant->memberUserIds());
        }

        if ($userIds === []) {
            return [];
        }

        /** @var list<string> $handles */
        $handles = ParticipantProfile::query()
            ->whereIn('user_id', array_values(array_unique($userIds)))
            ->whereNull('anonymized_at')
            ->whereNotNull('username')
            ->pluck('username')
            ->all();

        // Sorted here, without case, not by the database's collation.
        usort($handles, strcasecmp(...));

        return $handles;
    }
}
