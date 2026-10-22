<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Collection;
use Konventix\Competition\Data\CompetitionDemandRowData;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\AdmissionPresence;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ParticipantProfile;

/**
 * What the demand overview of an event shows (D-CMP-45), for competitions
 * `CompetitionsAdminQuery` has already proven (ADR-0015 step 4, R27): one
 * grouped read per kind of row across all of the event's competitions, not
 * one per competition, and every query escapes `BrandScope` (the admin host
 * resolves none, ADR-0029, and a relation count would re-apply it:
 * .ai/rules/app-modules-src.md).
 *
 * The same class prepares the CSV of one competition (`exportRows()`), so
 * the page and the file cannot disagree about who is in.
 */
final class DemandOverviewReader
{
    /**
     * The rows, and the two figures that are not sums of them: a person who
     * plays two competitions is one player of the event, and one who would
     * play both is one interested person.
     *
     * @param  ModelCollection<int, Competition>  $competitions
     * @return array{rows: list<CompetitionDemandRowData>, players: int, interested: int}
     */
    public function overview(ModelCollection $competitions): array
    {
        if ($competitions->isEmpty()) {
            return ['rows' => [], 'players' => 0, 'interested' => 0];
        }

        $ids = $competitions->modelKeys();

        /** @var Collection<int, Entrant> $entrants */
        $entrants = Entrant::withoutBrandScope()
            ->whereIn('competition_id', $ids)
            ->whereIn('state', Entrant::slotHoldingStates())
            ->get(['id', 'competition_id', 'competition_team_id', 'state']);

        /** @var array<string, list<string>> $membersByTeam team ULID => user ULIDs */
        $membersByTeam = CompetitionTeamMember::withoutBrandScope()
            ->whereIn('competition_team_id', $entrants->pluck('competition_team_id')->unique()->values())
            ->get(['competition_team_id', 'user_id'])
            ->groupBy('competition_team_id')
            ->map(fn (Collection $members): array => array_values($members->pluck('user_id')->map(strval(...))->all()))
            ->all();

        $interested = CompetitionInterest::withoutBrandScope()
            ->selectRaw('competition_id, count(*) as aggregate')
            ->whereIn('competition_id', $ids)
            ->groupBy('competition_id')
            ->pluck('aggregate', 'competition_id');

        $disciplines = Discipline::withoutBrandScope()
            ->whereIn('id', $competitions->pluck('discipline_id')->unique()->values())
            ->get(['id', 'name', 'team_size'])
            ->keyBy('id');

        $rows = array_values($competitions->map(function (Competition $competition) use ($entrants, $membersByTeam, $interested, $disciplines): CompetitionDemandRowData {
            /** @var Collection<int, Entrant> $mine */
            $mine = $entrants->where('competition_id', $competition->getKey());

            $players = $mine
                ->flatMap(fn (Entrant $entrant): array => $membersByTeam[$entrant->competition_team_id] ?? [])
                ->unique()
                ->count();

            $complete = $mine->filter(fn (Entrant $entrant): bool => $entrant->state !== EntrantState::Incomplete)->count();
            $held = $mine->count();

            /** @var Discipline|null $discipline */
            $discipline = $disciplines->get($competition->discipline_id);

            return new CompetitionDemandRowData(
                id: (string) $competition->getKey(),
                name: $competition->name,
                disciplineName: $discipline->name ?? '—',
                status: $competition->status,
                teamSize: max(1, $discipline->team_size ?? 1),
                entriesComplete: $complete,
                entriesIncomplete: $held - $complete,
                players: $players,
                interested: (int) ($interested[$competition->getKey()] ?? 0),
                maxEntrants: $competition->max_entrants,
                utilisation: $competition->max_entrants === null || $competition->max_entrants < 1
                    ? null
                    : (int) round($held * 100 / $competition->max_entrants),
                signupOpensAt: $competition->signup_opens_at?->toIso8601String(),
                signupClosesAt: $competition->signup_closes_at?->toIso8601String(),
            );
        })->all());

        return [
            'rows' => $rows,
            'players' => $entrants
                ->flatMap(fn (Entrant $entrant): array => $membersByTeam[$entrant->competition_team_id] ?? [])
                ->unique()
                ->count(),
            'interested' => CompetitionInterest::withoutBrandScope()
                ->whereIn('competition_id', $ids)
                ->distinct()
                ->count('user_id'),
        ];
    }

    /**
     * One line per player of every entry that holds a slot, in the order the
     * entries were made and the captain first (D-CMP-45): team, entry state,
     * captain or member, display name, public handle and the ticket's short
     * reference.
     *
     * **Two columns the brief named are not here.** The seat lives in
     * Resources, and Competition has no read model of it; the ticket
     * reference is the one the presence projection keeps from Admission's
     * events (`competition_admission_presence.ticket_reference`), empty for an
     * admission projected before that column existed until
     * `admission:announce-ownership` restates it.
     *
     * @return list<array{team: string, state: string, role: string, name: string, handle: string, ticket: string}>
     */
    public function exportRows(Competition $competition): array
    {
        /** @var Collection<int, Entrant> $entrants */
        $entrants = Entrant::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->whereIn('state', Entrant::slotHoldingStates())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $teams = CompetitionTeam::withoutBrandScope()
            ->whereIn('id', $entrants->pluck('competition_team_id')->unique()->values())
            ->get()
            ->keyBy('id');

        /** @var Collection<int, CompetitionTeamMember> $members */
        $members = CompetitionTeamMember::withoutBrandScope()
            ->whereIn('competition_team_id', $teams->keys())
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $userIds = array_values($members->pluck('user_id')->map(strval(...))->unique()->all());

        $profiles = $userIds === []
            ? collect()
            : ParticipantProfile::query()->whereIn('user_id', $userIds)->get(['user_id', 'display_name', 'username'])->keyBy('user_id');

        $tickets = $userIds === []
            ? []
            : AdmissionPresence::referencesFor($competition->brand_id, $competition->event_id, $userIds);

        $rows = [];

        foreach ($entrants as $entrant) {
            /** @var CompetitionTeam|null $team */
            $team = $teams->get($entrant->competition_team_id);

            $roster = $members
                ->where('competition_team_id', $entrant->competition_team_id)
                ->sortBy(fn (CompetitionTeamMember $member): int => $member->role === TeamRole::Captain ? 0 : 1)
                ->values();

            foreach ($roster as $member) {
                $userId = (string) $member->user_id;
                $profile = $profiles->get($userId);

                $rows[] = [
                    'team' => $team->name ?? '—',
                    'state' => $entrant->state->value,
                    'role' => $member->role->value,
                    'name' => $profile->display_name ?? '—',
                    'handle' => $profile->username ?? '',
                    'ticket' => $tickets[$userId] ?? '',
                ];
            }
        }

        return $rows;
    }
}
