<?php

declare(strict_types=1);

namespace Konventix\Staffing\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Konventix\Staffing\Data\RosterAssignmentData;
use Konventix\Staffing\Data\RosterData;
use Konventix\Staffing\Data\RosterEventData;
use Konventix\Staffing\Data\RosterNextShiftData;
use Konventix\Staffing\Data\RosterPermissionsData;
use Konventix\Staffing\Data\RosterRoleData;
use Konventix\Staffing\Data\RosterShiftData;
use Konventix\Staffing\Data\RosterSummaryData;
use Konventix\Staffing\Data\RosterTeamData;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\StafferProfile;
use Konventix\Staffing\Models\Team;

/**
 * The console roster board of one event (design §4.1, #130).
 *
 * Takes an `EventSummary` the caller has already scoped to the console
 * (`ScopesToOperator::findEventSummary()`), and reads with
 * `withoutBrandScope()` plus explicit `brand_id`/`event_id` predicates only
 * (ADR-0010) — `BrandScope` hardens to zero rows on the admin host.
 *
 * Four queries whatever the size of the event: teams, shifts with their
 * roles and live assignments (three), and one `StafferProfile` lookup for
 * every assignee and assigner. Only `offered` and `accepted` assignments are
 * live: a cancelled shift has released its people and shows empty roles.
 *
 * Filters (`team`, `day`, `gaps`, `mine`) narrow `shifts` only; the summary
 * and the team list always describe the whole event. A team or day id the
 * event does not have ignores its filter.
 *
 * The `can` flags ask the gate about the current user — the viewer the
 * controller authorised.
 */
final class RosterQuery
{
    /**
     * @param  array{team?: string|null, day?: string|null, gaps?: bool, mine?: bool}  $filters
     */
    public function handle(EventSummary $event, string $viewerUserId, array $filters = []): RosterData
    {
        $tz = $event->eventTimezone();
        $days = $event->programmeDays();

        $teams = $this->teamModels($event);

        $shifts = Shift::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->where('event_id', $event->event_id)
            ->orderBy('starts_at')
            ->get();

        $shiftIds = $shifts->modelKeys();

        /** @var Collection<string, Collection<int, ShiftRole>> $rolesByShift */
        $rolesByShift = ShiftRole::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->whereIn('shift_id', $shiftIds)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('shift_id');

        /** @var Collection<string, Collection<int, Assignment>> $assignmentsByRole */
        $assignmentsByRole = Assignment::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->whereIn('shift_id', $shiftIds)
            ->whereIn('state', [AssignmentState::Offered->value, AssignmentState::Accepted->value])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('shift_role_id');

        $people = $this->profiles($assignmentsByRole->flatten(1));

        $rows = $shifts->map(fn (Shift $shift): RosterShiftData => $this->shiftRow(
            $shift,
            $rolesByShift->get($shift->id, collect()),
            $assignmentsByRole,
            $people,
            $viewerUserId,
            $event,
            $tz,
        ));

        $sequence = [];
        foreach ($days as $index => $day) {
            $sequence[$day['day_id']] = $index;
        }

        $sorted = $rows->sort(function (RosterShiftData $a, RosterShiftData $b) use ($sequence): int {
            $dayA = $a->dayId === null ? PHP_INT_MAX : ($sequence[$a->dayId] ?? PHP_INT_MAX);
            $dayB = $b->dayId === null ? PHP_INT_MAX : ($sequence[$b->dayId] ?? PHP_INT_MAX);

            // Stable sort over rows already ordered by `starts_at`.
            return $dayA <=> $dayB;
        })->values();

        $teamNames = $teams->pluck('name', 'id')->all();

        return new RosterData(
            event: RosterEventData::fromSummary($event),
            teams: $teams->map(fn (Team $team): RosterTeamData => self::teamRow($team))->values()->all(),
            shifts: $this->filter($sorted, $filters, $teamNames, $sequence, $viewerUserId)->values()->all(),
            summary: $this->summary($sorted, $shifts, $teamNames, $viewerUserId, $tz),
            can: new RosterPermissionsData(
                manageTeams: Gate::allows(Permission::ManageTeams->value),
                manageShifts: Gate::allows(Permission::ManageShifts->value),
                manageShiftRoles: Gate::allows(Permission::ManageShiftRoles->value),
                manageAssignments: Gate::allows(Permission::ManageAssignments->value),
                claimOwnShifts: Gate::allows(Permission::ClaimOwnShifts->value),
            ),
            viewerUserId: $viewerUserId,
        );
    }

    /**
     * The teams of an event alone, for the teams page.
     *
     * @return array<int, RosterTeamData>
     */
    public function teams(EventSummary $event): array
    {
        return $this->teamModels($event)
            ->map(fn (Team $team): RosterTeamData => self::teamRow($team))
            ->values()
            ->all();
    }

    /**
     * By name, each with `shifts_count` over every shift of the team. The
     * count's subquery escapes `BrandScope` too; `team_id` already pins it
     * to the brand.
     *
     * @return Collection<int, Team>
     */
    private function teamModels(EventSummary $event): Collection
    {
        return Team::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->where('event_id', $event->event_id)
            ->withCount(['shifts' => fn ($query) => $query->withoutGlobalScopes()])
            ->orderBy('name')
            ->get();
    }

    private static function teamRow(Team $team): RosterTeamData
    {
        return new RosterTeamData(
            id: $team->id,
            name: $team->name,
            area: $team->area,
            requiresApproval: $team->requires_approval,
            shiftCount: (int) $team->getAttribute('shifts_count'),
        );
    }

    /**
     * @param  Collection<int, ShiftRole>  $roles
     * @param  Collection<string, Collection<int, Assignment>>  $assignmentsByRole
     * @param  array<string, StafferProfile>  $people
     */
    private function shiftRow(Shift $shift, Collection $roles, Collection $assignmentsByRole, array $people, string $viewerUserId, EventSummary $event, string $tz): RosterShiftData
    {
        $state = match (true) {
            $shift->isCancelled() => 'cancelled',
            $shift->isPublished() => 'published',
            default => 'draft',
        };

        $roleRows = $roles->map(fn (ShiftRole $role): RosterRoleData => new RosterRoleData(
            id: $role->id,
            name: $role->name,
            admissionRole: $role->admission_role,
            requiredHeadcount: $role->required_headcount,
            assignments: $assignmentsByRole->get($role->id, collect())
                ->map(fn (Assignment $assignment): RosterAssignmentData => new RosterAssignmentData(
                    id: $assignment->id,
                    userId: $assignment->user_id,
                    displayName: ($people[$assignment->user_id] ?? null)?->display_name,
                    username: ($people[$assignment->user_id] ?? null)?->username,
                    state: $assignment->state->value,
                    mine: $assignment->user_id === $viewerUserId,
                    assignedByName: $assignment->assigned_by_user_id === null
                        ? null
                        : ($people[$assignment->assigned_by_user_id] ?? null)?->display_name,
                ))->values()->all(),
        ))->values()->all();

        $filled = 0;
        foreach ($roleRows as $role) {
            foreach ($role->assignments as $assignment) {
                $filled += $assignment->state === AssignmentState::Accepted->value ? 1 : 0;
            }
        }

        return new RosterShiftData(
            id: $shift->id,
            teamId: $shift->team_id,
            title: $shift->title,
            startsAt: $shift->starts_at->toImmutable()->setTimezone($tz)->toIso8601String(),
            endsAt: $shift->ends_at->toImmutable()->setTimezone($tz)->toIso8601String(),
            dayId: $event->dayCovering($shift->starts_at->toImmutable()),
            state: $state,
            version: $shift->version,
            filled: $filled,
            required: array_sum(array_map(static fn (RosterRoleData $role): int => $role->requiredHeadcount, $roleRows)),
            coverage: RosterShiftData::coverageOf($state, $roleRows),
            roles: $roleRows,
        );
    }

    /**
     * Every assignee and assigner, in one lookup.
     *
     * @param  Collection<int, Assignment>  $assignments
     * @return array<string, StafferProfile>
     */
    private function profiles(Collection $assignments): array
    {
        $ids = $assignments
            ->flatMap(fn (Assignment $assignment): array => array_filter([$assignment->user_id, $assignment->assigned_by_user_id]))
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        return StafferProfile::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
    }

    /**
     * @param  Collection<int, RosterShiftData>  $rows
     * @param  array{team?: string|null, day?: string|null, gaps?: bool, mine?: bool}  $filters
     * @param  array<string, string>  $teamNames
     * @param  array<string, int>  $sequence
     * @return Collection<int, RosterShiftData>
     */
    private function filter(Collection $rows, array $filters, array $teamNames, array $sequence, string $viewerUserId): Collection
    {
        $team = $filters['team'] ?? null;
        $day = $filters['day'] ?? null;

        if (is_string($team) && array_key_exists($team, $teamNames)) {
            $rows = $rows->filter(fn (RosterShiftData $row): bool => $row->teamId === $team);
        }

        if (is_string($day) && array_key_exists($day, $sequence)) {
            $rows = $rows->filter(fn (RosterShiftData $row): bool => $row->dayId === $day);
        }

        if ($filters['gaps'] ?? false) {
            $rows = $rows->filter(fn (RosterShiftData $row): bool => $row->coverage === RosterShiftData::COVERAGE_GAP);
        }

        if ($filters['mine'] ?? false) {
            $rows = $rows->filter(fn (RosterShiftData $row): bool => self::hasViewer($row, $viewerUserId));
        }

        return $rows;
    }

    private static function hasViewer(RosterShiftData $row, string $viewerUserId): bool
    {
        foreach ($row->roles as $role) {
            foreach ($role->assignments as $assignment) {
                if ($assignment->userId === $viewerUserId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Over the whole event, filters aside: published, not cancelled shifts.
     *
     * @param  Collection<int, RosterShiftData>  $rows
     * @param  Collection<int, Shift>  $shifts
     * @param  array<string, string>  $teamNames
     */
    private function summary(Collection $rows, Collection $shifts, array $teamNames, string $viewerUserId, string $tz): RosterSummaryData
    {
        $live = $rows->filter(fn (RosterShiftData $row): bool => $row->state === 'published');

        $openOffers = 0;
        foreach ($live as $row) {
            foreach ($row->roles as $role) {
                foreach ($role->assignments as $assignment) {
                    $openOffers += $assignment->state === AssignmentState::Offered->value ? 1 : 0;
                }
            }
        }

        $now = CarbonImmutable::now();
        $starts = $shifts->mapWithKeys(fn (Shift $shift): array => [$shift->id => $shift->starts_at->toImmutable()]);

        $next = $live
            ->filter(fn (RosterShiftData $row): bool => $starts[$row->id]->greaterThanOrEqualTo($now) && $this->acceptedBy($row, $viewerUserId))
            ->sortBy(fn (RosterShiftData $row): int => $starts[$row->id]->getTimestamp())
            ->first();

        return new RosterSummaryData(
            publishedShifts: $live->count(),
            filled: (int) $live->sum(fn (RosterShiftData $row): int => $row->filled),
            required: (int) $live->sum(fn (RosterShiftData $row): int => $row->required),
            openOffers: $openOffers,
            nextShift: $next === null ? null : new RosterNextShiftData(
                title: $next->title,
                teamName: $teamNames[$next->teamId] ?? '',
                startsAt: $starts[$next->id]->setTimezone($tz)->toIso8601String(),
            ),
        );
    }

    private function acceptedBy(RosterShiftData $row, string $viewerUserId): bool
    {
        foreach ($row->roles as $role) {
            foreach ($role->assignments as $assignment) {
                if ($assignment->userId === $viewerUserId && $assignment->state === AssignmentState::Accepted->value) {
                    return true;
                }
            }
        }

        return false;
    }
}
