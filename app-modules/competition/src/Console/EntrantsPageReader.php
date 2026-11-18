<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Competition\Data\EntrantInterestedData;
use Konventix\Competition\Data\EntrantRosterMemberData;
use Konventix\Competition\Data\EntrantRosterRowData;
use Konventix\Competition\Data\PersonOptionData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Competition\Seeding\SwissLateEntry;
use Konventix\Platform\Users\UserDirectory;

/**
 * The field of a competition `CompetitionsAdminQuery` has already proven
 * (design §5.2, §5.4, §5.5; ADR-0015 step 4, R27): every entrant with its
 * roster and the seats still missing, the interested list the fill-up picks
 * from, the teams a member may be moved to — and the roster editor's person
 * search. Brand explicit, never through the ambient scope (ADR-0029).
 */
final class EntrantsPageReader
{
    public function __construct(
        private readonly UserDirectory $users,
        private readonly SwissLateEntry $lateEntry,
    ) {}

    /**
     * @return array{competition: array<string, mixed>, entrants: list<array<string, mixed>>, interested: list<array<string, mixed>>, teams: list<array{id: string, name: string}>}
     */
    public function props(Competition $competition): array
    {
        /** @var Discipline|null $discipline */
        $discipline = Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->first();
        $teamSize = max(1, $discipline->team_size ?? 1);

        /** @var Collection<int, Entrant> $entrants */
        $entrants = Entrant::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->orderBy('created_at')
            ->get();

        /** @var Collection<int, CompetitionTeam> $teams */
        $teams = CompetitionTeam::withoutBrandScope()
            ->whereIn('id', $entrants->pluck('competition_team_id')->unique())
            ->get()
            ->keyBy('id');

        $interests = CompetitionInterest::forCompetition($competition->brand_id, (string) $competition->getKey());

        $names = ParticipantProfile::displayNamesFor(array_values(array_merge(
            $teams->flatMap(fn (CompetitionTeam $team): array => $team->memberUserIds())->all(),
            $interests->pluck('user_id')->map(strval(...))->all(),
        )));

        $late = $teamSize === 1 ? $this->lateEntryState($competition) : null;

        return [
            'competition' => [
                'id' => (string) $competition->getKey(),
                'name' => $competition->name,
                'status' => $competition->status->value,
                'teamSize' => $teamSize,
                'maxEntrants' => $competition->max_entrants,
                // #793: a running Swiss stage that still takes a late entry offers "Add an entry".
                'lateEntryOpen' => $late !== null && $late['reason'] === null,
                // #797: why a drawn Swiss stage takes nobody, so the page says it instead of hiding the control.
                'lateEntryReason' => $late['reason'] ?? null,
            ],
            'entrants' => array_values($entrants->map(function (Entrant $entrant) use ($teams, $names, $teamSize): array {
                $team = $teams->get($entrant->competition_team_id);
                $roster = $team?->memberUserIds() ?? [];

                return (new EntrantRosterRowData(
                    id: (string) $entrant->getKey(),
                    state: $entrant->state,
                    withdrawalReason: $entrant->withdrawal_reason,
                    teamId: $entrant->competition_team_id,
                    teamName: $team->name ?? '—',
                    inviteCode: $team->invite_code ?? null,
                    missing: max(0, $teamSize - count($roster)),
                    members: array_map(
                        fn (string $userId): EntrantRosterMemberData => new EntrantRosterMemberData($userId, $names[$userId] ?? '—'),
                        $roster,
                    ),
                ))->toArray();
            })->all()),
            // The list the fill-up picks from, oldest first, so the person
            // who spoke up first is offered first (§5.3).
            'interested' => array_values($interests->map(fn (CompetitionInterest $interest): array => (new EntrantInterestedData(
                userId: (string) $interest->user_id,
                displayName: $names[(string) $interest->user_id] ?? '—',
                note: $interest->note,
            ))->toArray())->all()),
            'teams' => array_values($teams->map(fn (CompetitionTeam $team): array => [
                'id' => (string) $team->getKey(),
                'name' => $team->name,
            ])->all()),
        ];
    }

    /**
     * Where late entry stands for a drawn Swiss first stage of a started or
     * signup-closed competition: `reason` is null when a late entry would be
     * taken, else the sentence `SwissLateEntry::refusal()` words. Null when
     * there is no such stage, so there is nothing to explain.
     *
     * @return array{reason: string|null}|null
     */
    private function lateEntryState(Competition $competition): ?array
    {
        if (! in_array($competition->status, [CompetitionStatus::Running, CompetitionStatus::SignupClosed], true)) {
            return null;
        }

        $stage = $this->lateEntry->stageOf($competition);

        return $stage === null ? null : ['reason' => $this->lateEntry->refusal($stage)];
    }

    /**
     * The roster editor's person search (§5.2): empty below two characters —
     * a one-letter search over a whole LAN is a list, not an answer. The
     * account e-mail lives in Identity (#486): the directory is asked,
     * scoped to the competition's brand, and only its e-mail leg counts — a
     * hit on the account name alone would link a real name to a
     * pseudonymous profile. The caller gates it: this reader runs no
     * capability check of its own.
     *
     * @return list<PersonOptionData>
     */
    public function people(Competition $competition, string $term): array
    {
        if (mb_strlen($term) < 2) {
            return [];
        }

        $alsoUserIds = array_column(array_filter(
            $this->users->search($term, [$competition->brand_id], 50),
            fn (array $hit): bool => mb_stripos($hit['email'], $term) !== false,
        ), 'id');

        return array_values(ParticipantProfile::searchEligible($competition->brand_id, $competition->event_id, $term, 10, $alsoUserIds)
            ->map(fn (ParticipantProfile $profile): PersonOptionData => new PersonOptionData(
                userId: $profile->user_id,
                displayName: $profile->display_name,
                username: $profile->username,
            ))
            ->all());
    }
}
