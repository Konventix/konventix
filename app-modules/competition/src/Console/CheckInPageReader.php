<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Competition\Data\CheckInDeskMemberData;
use Konventix\Competition\Data\CheckInDeskRowData;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ParticipantProfile;

/**
 * The desk's check-in list (design §6, §9; ADR-0015 step 4, R27) for a
 * competition and the entrants `CheckInListQuery` has already read: who is
 * here, and who may be let in. With `requires_event_check_in` each roster
 * shows which members the door has seen — read from this module's own
 * `competition_admission_presence`, never from Admission (ADR-0004) — in
 * one query for the whole field.
 */
final class CheckInPageReader
{
    /**
     * @param  Collection<int, Entrant>  $entrants
     * @return array{competition: array<string, mixed>, entrants: list<array<string, mixed>>}
     */
    public function props(Competition $competition, Collection $entrants): array
    {
        /** @var Collection<int, CompetitionTeam> $teams */
        $teams = CompetitionTeam::withoutBrandScope()
            ->whereIn('id', $entrants->pluck('competition_team_id')->unique())
            ->get()
            ->keyBy('id');

        /** @var array<string, list<string>> $rosters */
        $rosters = [];

        foreach ($entrants as $entrant) {
            $rosters[(string) $entrant->getKey()] = $teams->get($entrant->competition_team_id)?->memberUserIds() ?? [];
        }

        /** @var list<string> $everyone */
        $everyone = array_values(array_unique(array_merge([], ...array_values($rosters))));

        $names = ParticipantProfile::displayNamesFor($everyone);

        $atTheDoor = $competition->requires_event_check_in
            ? AdmissionPresence::seenAtTheDoor($competition->brand_id, $competition->event_id, $everyone)
            : $everyone;

        return [
            'competition' => [
                'id' => (string) $competition->getKey(),
                'name' => $competition->name,
                'status' => $competition->status->value,
                'checkInMode' => $competition->check_in_mode->value,
                'checkInModeLabel' => $competition->check_in_mode->label(),
                'requiresEventCheckIn' => $competition->requires_event_check_in,
                'checkInOpensMinutesBefore' => $competition->check_in_opens_minutes_before,
                // A null start is why the self-service window can never
                // open (design §6); the page says so rather than hiding it.
                'startsAt' => $competition->starts_at?->toIso8601String(),
                'selfServiceOpensAt' => $competition->selfServiceCheckInOpensAt()?->toIso8601String(),
                'selfServiceIsOpen' => $competition->selfServiceCheckInIsOpen(),
            ],
            'entrants' => array_values($entrants->map(function (Entrant $entrant) use ($teams, $rosters, $names, $atTheDoor, $competition): array {
                $roster = $rosters[(string) $entrant->getKey()];

                return (new CheckInDeskRowData(
                    id: (string) $entrant->getKey(),
                    state: $entrant->state,
                    teamName: $teams->get($entrant->competition_team_id)->name ?? '—',
                    checkedInAt: $entrant->checked_in_at?->toIso8601String(),
                    ready: $entrant->isReadyFor($competition->check_in_mode),
                    members: array_map(
                        fn (string $userId): CheckInDeskMemberData => new CheckInDeskMemberData(
                            userId: $userId,
                            displayName: $names[$userId] ?? '—',
                            atTheDoor: in_array($userId, $atTheDoor, true),
                        ),
                        $roster,
                    ),
                ))->toArray();
            })->all()),
        ];
    }
}
