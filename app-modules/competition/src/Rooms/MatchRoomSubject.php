<?php

declare(strict_types=1);

namespace Konventix\Competition\Rooms;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EventSummary;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Competition\Rooms\Concerns\AnswersForCompetitionRooms;
use Konventix\Platform\Rooms\RoomSubjectDescription;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectType;

/**
 * A match's room (spec A3.2, ADR-0078): exists once the match's competition
 * left `draft` and both slots hold an entrant; read by the rosters of the
 * two sides' active entrants and by the desk; written while the match is
 * neither finished nor cancelled — a voided and replayed match is writable
 * again because its state leaves `finished`; moderated by the desk.
 * Spectators and other entrants never see it. The role label is the side's
 * slot position (`side_a` = 1, `side_b` = 2), else `staff`.
 *
 * Writing follows the match's state and its competition's (controller
 * ruling, 0.21.0): a finished or cancelled match is read-only, and so is
 * every match of a finished or cancelled competition, whatever state the
 * match itself was left in.
 *
 * `exists()`/`describe()`/`sideNames()` answer for any brand (listeners,
 * the sweep, the GDPR export and the console resolve none) and `describe()`
 * always names the competition's event, so the room closes on
 * `EventConcluded` and is swept. The `can*()` answers are for the brand this
 * request may reach (`AnswersForCompetitionRooms::reachable()`).
 */
final class MatchRoomSubject implements RoomSubjectType
{
    use AnswersForCompetitionRooms;

    /** Spec A7.4: 90 days after the event concludes. */
    public const int RETENTION_DAYS = 90;

    public function module(): string
    {
        return CompetitionServiceProvider::moduleName();
    }

    public function kind(): RoomSubjectKind
    {
        return RoomSubjectKind::MatchRoom;
    }

    public function exists(string $subjectId): bool
    {
        return $this->readRoomMatch($subjectId) !== null;
    }

    public function describe(string $subjectId): RoomSubjectDescription
    {
        /** @var CompetitionMatch $match */
        $match = CompetitionMatch::withoutBrandScope()->findOrFail($subjectId);
        /** @var Competition $competition */
        $competition = Competition::withoutBrandScope()->findOrFail($match->competition_id);

        $slug = EventSummary::withoutBrandScope()
            ->forBrand($match->brand_id)
            ->where('event_id', $competition->event_id)
            ->value('slug');

        return new RoomSubjectDescription(
            brandId: $match->brand_id,
            eventId: $competition->event_id,
            title: __('Round :round', ['round' => (string) $match->round]).' · '.implode(' '.__('vs').' ', $this->sideNames($match)),
            url: is_string($slug)
                ? route('competition.match.page', ['slug' => $slug, 'competition' => $competition->slug, 'match' => $match->id], absolute: false).'#chat'
                : null,
            retentionDays: self::RETENTION_DAYS,
        );
    }

    public function brandOf(string $subjectId): ?string
    {
        $brandId = CompetitionMatch::withoutBrandScope()->whereKey($subjectId)->value('brand_id');

        return is_string($brandId) ? $brandId : null;
    }

    public function canRead(Authenticatable $user, string $subjectId): bool
    {
        $match = $this->visible($subjectId);

        return $match !== null && ($this->isStaff($user) || $this->positionOf($match, $user) !== null);
    }

    public function canWrite(Authenticatable $user, string $subjectId): bool
    {
        $match = $this->visible($subjectId);

        return $match !== null
            && ! in_array($match->state, [MatchState::Finished, MatchState::Cancelled], true)
            && ! $this->competitionEnded($match)
            && $this->canRead($user, $subjectId);
    }

    public function canModerate(Authenticatable $user, string $subjectId): bool
    {
        return $this->visible($subjectId) !== null && $this->isStaff($user);
    }

    public function roleOf(Authenticatable $user, string $subjectId): ?string
    {
        $match = $this->visible($subjectId);

        if ($match === null) {
            return null;
        }

        return match ($this->positionOf($match, $user)) {
            1 => 'side_a',
            2 => 'side_b',
            default => $this->isStaff($user) ? 'staff' : null,
        };
    }

    public function rolesOf(array $users, string $subjectId): array
    {
        $match = $this->visible($subjectId);

        if ($match === null || $users === []) {
            return [];
        }

        $userIds = array_map($this->userKey(...), $users);

        // One read for every person's side: the lowest slot position of an
        // active entrant whose team they are on, as `positionOf()` has it.
        $positions = [];

        $slots = (new MatchSlot)->getTable();
        $entrants = (new Entrant)->getTable();
        $members = (new CompetitionTeamMember)->getTable();

        $rows = MatchSlot::withoutBrandScope()
            ->forBrand($match->brand_id)
            ->where($slots.'.competition_match_id', $match->id)
            ->join($entrants, $entrants.'.id', '=', $slots.'.entrant_id')
            ->join($members, $members.'.competition_team_id', '=', $entrants.'.competition_team_id')
            ->where($entrants.'.brand_id', $match->brand_id)
            ->where($members.'.brand_id', $match->brand_id)
            ->whereIn($entrants.'.state', $this->activeStates())
            ->whereIn($members.'.user_id', $userIds)
            ->get([$members.'.user_id as member_id', $slots.'.position as slot_position']);

        foreach ($rows as $row) {
            $member = (string) $row->getAttribute('member_id');
            $position = (int) $row->getAttribute('slot_position');
            $positions[$member] = min($positions[$member] ?? $position, $position);
        }

        $roles = [];

        foreach ($users as $user) {
            $key = $this->userKey($user);
            $role = match ($positions[$key] ?? null) {
                1 => 'side_a',
                2 => 'side_b',
                default => $this->isStaff($user) ? 'staff' : null,
            };

            if ($role !== null) {
                $roles[$key] = $role;
            }
        }

        return $roles;
    }

    /**
     * Team names by slot position, as the page names the sides. Public: the
     * page's chat slot hands them to the room so the timeline's system lines
     * can say "Team Rot" rather than "side 1" (spec A3.4, S15-16).
     *
     * @return array<int, string>
     */
    public function sideNames(CompetitionMatch $match): array
    {
        $slots = MatchSlot::withoutBrandScope()
            ->where('competition_match_id', $match->id)
            ->orderBy('position')
            ->get(['position', 'entrant_id']);

        $teamIds = Entrant::withoutBrandScope()
            ->whereIn('id', $slots->pluck('entrant_id')->filter()->all())
            ->pluck('competition_team_id', 'id');

        $names = CompetitionTeam::withoutBrandScope()
            ->whereIn('id', $teamIds->values()->all())
            ->pluck('name', 'id');

        $sides = [];

        foreach ($slots as $slot) {
            $teamId = $slot->entrant_id === null ? null : ($teamIds[$slot->entrant_id] ?? null);
            $sides[(int) $slot->position] = $teamId === null ? '—' : (string) ($names[$teamId] ?? '—');
        }

        return $sides;
    }

    private function competitionEnded(CompetitionMatch $match): bool
    {
        return in_array($this->competitionOf($match->competition_id)?->status, [CompetitionStatus::Finished, CompetitionStatus::Cancelled], true);
    }

    /**
     * The match, when it has a room (its competition left `draft`, both
     * slots hold an entrant) and this request may answer for its brand —
     * so a direct caller (`RoomActivity`, the desk) is never answered for a
     * room that cannot exist.
     */
    private function visible(string $subjectId): ?CompetitionMatch
    {
        $match = $this->roomMatch($subjectId);

        return $match !== null && $this->reachable($match->brand_id) ? $match : null;
    }

    /**
     * The match when it has a room, for any brand, read once per request for
     * the `can*()` answers.
     */
    private function roomMatch(string $subjectId): ?CompetitionMatch
    {
        return $this->memo()->remember('match:'.$subjectId, fn (): ?CompetitionMatch => $this->readRoomMatch($subjectId, remembered: true));
    }

    /**
     * The match when it has a room, for any brand, read afresh: `exists()` is
     * never remembered, because a slot filled earlier in the same request
     * (a bracket advance) makes the room exist. `$remembered` lets the
     * `can*()` path share the request's competition row.
     */
    private function readRoomMatch(string $subjectId, bool $remembered = false): ?CompetitionMatch
    {
        /** @var CompetitionMatch|null $match */
        $match = CompetitionMatch::withoutBrandScope()->whereKey($subjectId)->first();

        if ($match === null) {
            return null;
        }

        $competition = $remembered ? $this->competitionOf($match->competition_id) : $this->readCompetition($match->competition_id);

        if ($competition === null || $competition->status === CompetitionStatus::Draft) {
            return null;
        }

        $entrants = MatchSlot::withoutBrandScope()->where('competition_match_id', $match->id)->pluck('entrant_id');

        return $entrants->count() >= 2 && ! $entrants->contains(null) ? $match : null;
    }

    /**
     * The slot position of the active side whose roster this person is on.
     */
    private function positionOf(CompetitionMatch $match, Authenticatable $user): ?int
    {
        return $this->memo()->remember('position:'.$match->id.':'.$this->userKey($user), fn (): ?int => $this->readPositionOf($match, $user));
    }

    private function readPositionOf(CompetitionMatch $match, Authenticatable $user): ?int
    {
        /** @var MatchSlot|null $slot */
        $slot = MatchSlot::withoutBrandScope()
            ->forBrand($match->brand_id)
            ->where('competition_match_id', $match->id)
            ->whereIn('entrant_id', Entrant::withoutBrandScope()
                ->forBrand($match->brand_id)
                ->select('id')
                ->whereIn('state', $this->activeStates())
                ->whereIn('competition_team_id', $this->teamsOf($user, $match->brand_id)))
            ->orderBy('position')
            ->first();

        return $slot === null ? null : (int) $slot->position;
    }
}
