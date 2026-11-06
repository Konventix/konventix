<?php

declare(strict_types=1);

namespace Konventix\Competition\Pages;

use Illuminate\Database\Eloquent\Collection;
use Konventix\Competition\Data\MyTeamData;
use Konventix\Competition\Data\MyTeamEntryData;
use Konventix\Competition\Data\MyTeamMemberData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Support\ParticipantHandles;
use Konventix\Competition\Teams\JoinLink;
use Konventix\Competition\Teams\JoinLinkQr;

/**
 * "Meine Turniere" (design §10) assembled from the person's teams, which
 * `MyTeamsQuery` has already read (ADR-0015 step 4, R27): their entries,
 * the competitions behind them, each team's event zone, the roster, and the
 * open results of their sides. Brand-scoped reads, the brand host's.
 *
 * A teammate is a handle (`username`, a profile link where Community is on),
 * never the display name and no account ULID (ADR-0065): the page belongs to
 * a participant, and the people on it are other participants.
 */
final class MyTournamentsPage
{
    public function __construct(
        private readonly MyOpenResults $results,
        private readonly JoinLink $joinLink,
        private readonly JoinLinkQr $joinQr,
        private readonly ParticipantHandles $handles,
    ) {}

    /**
     * @param  Collection<int, CompetitionTeam>  $teams  the viewer's teams, ordered by name
     * @return array<string, mixed>
     */
    public function props(string $userId, string $brandId, Collection $teams): array
    {
        $entrants = Entrant::query()
            ->whereIn('competition_team_id', $teams->modelKeys())
            ->get()
            ->groupBy('competition_team_id');

        $competitions = Competition::query()
            ->whereIn('id', $entrants->flatten()->pluck('competition_id')->unique())
            ->get()
            ->keyBy('id');

        // Each team's event zone, so "Check-in ab …" reads on the event's
        // wall clock like every other time on the tournament pages (ADR-0027,
        // final review, part 3, I1). Null for an event the projection has
        // not heard of, and the page then falls back to the reader's zone.
        /** @var array<string, string|null> $timezones */
        $timezones = EventSummary::query()
            ->whereIn('event_id', $teams->pluck('event_id')->unique()->values())
            ->pluck('timezone', 'event_id')
            ->all();

        $roster = $this->handles->for(
            array_values($teams->flatMap(fn (CompetitionTeam $team): array => $team->memberUserIds())->unique()->all()),
            auth()->user(),
        );

        $entrantIds = array_values(array_map(strval(...), $entrants->flatten()->pluck('id')->all()));

        return [
            'brandId' => $brandId,
            // §10: the reports waiting on this person's side, and their
            // leaderboard scores with the desk's verdict on each.
            'pendingConfirmations' => $this->results->pendingConfirmations($entrantIds),
            'scoreEntries' => $this->results->scoreEntries($entrantIds),
            // §10 "Freshness": polled while any of their competitions runs.
            'pollSeconds' => $competitions->contains(
                fn (Competition $competition): bool => $competition->status === CompetitionStatus::Running,
            ) ? TournamentPages::POLL_SECONDS : null,
            'teams' => $teams->map(function (CompetitionTeam $team) use (
                $userId,
                $entrants,
                $competitions,
                $roster,
                $timezones,
                $brandId,
            ): array {
                $isCaptain = $team->isCaptain($userId);
                // D-CMP-47: the join link and its QR code, for the captain
                // only, like the code they are made of.
                $joinUrl = $isCaptain ? $this->joinLink->for($brandId, $team->invite_code) : null;

                return (new MyTeamData(
                    id: (string) $team->getKey(),
                    name: $team->name,
                    eventId: $team->event_id,
                    eventTimezone: $timezones[$team->event_id] ?? null,
                    isCaptain: $isCaptain,
                    // The code is a shared secret: only the captain sees it,
                    // because only the captain is accountable for where it
                    // ends up (§5.2).
                    inviteCode: $isCaptain ? $team->invite_code : null,
                    joinUrl: $joinUrl,
                    joinQrSvg: $joinUrl === null ? null : $this->joinQr->svg($joinUrl),
                    members: array_map(
                        fn (string $memberId): MyTeamMemberData => new MyTeamMemberData(
                            username: ($roster[$memberId] ?? null)?->username,
                            profileUrl: ($roster[$memberId] ?? null)?->profileUrl,
                            isYou: $memberId === $userId,
                        ),
                        $team->memberUserIds(),
                    ),
                    entries: array_values($entrants->get((string) $team->getKey(), collect())
                        ->map(function (Entrant $entrant) use ($competitions, $isCaptain): MyTeamEntryData {
                            /** @var Competition|null $competition */
                            $competition = $competitions->get($entrant->competition_id);

                            return new MyTeamEntryData(
                                id: (string) $entrant->getKey(),
                                state: $entrant->state,
                                withdrawalReason: $entrant->withdrawal_reason,
                                withdrawalLabel: $entrant->withdrawal_reason?->label(),
                                competitionName: $competition->name ?? '—',
                                competitionStatus: $competition?->status,
                                // Check-in (§6). `checkInMode` is sent so the
                                // page can say *why* there is no button.
                                checkInMode: $competition?->check_in_mode,
                                checkedInAt: $entrant->checked_in_at?->toIso8601String(),
                                checkInOpensAt: $competition?->selfServiceCheckInOpensAt()?->toIso8601String(),
                                // The captain's button. Membership alone is
                                // not enough — §6 says the captain does it —
                                // and the Action refuses anything this misses.
                                canCheckIn: $isCaptain
                                    && $entrant->state === EntrantState::Registered
                                    && $competition !== null
                                    && $competition->selfServiceCheckInIsOpen(),
                            );
                        })
                        ->all()),
                ))->toArray();
            })->values()->all(),
        ];
    }
}
