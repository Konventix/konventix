<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Floor;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Identity\Models\User;
use Konventix\Staffing\Actions\AddCrewMember;
use Konventix\Staffing\Actions\AssignShiftRole;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\ConfirmAssignment;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\DeclineAssignment;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\ReleaseAssignment;
use Konventix\Staffing\Actions\SetCrewTeamFunction;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Data\ShiftRoleInput;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Exceptions\ShiftOutsideEventSpan;
use Konventix\Staffing\Exceptions\ShiftRoleUnavailableException;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;
use LogicException;

/**
 * The crew of each showcase event (STORY.md "Staffing"): the five teams of
 * the slice contract, shifts across the event days, and people on them in
 * every state an Action can reach — accepted (a self-service claim, a lead's
 * confirmation of an offer, or a lead's assignment), offered (waiting for a
 * lead), declined, released by a lead, given back by the holder — plus one
 * cancelled and one unpublished shift on Vorverkauf.
 *
 * Phases: teams in `Floor`, shifts in `Catalogue` (created and published),
 * people in `Entries` (spread over the window for past events), what happens
 * during the event in `Live` (a release, a give-back; on the live edition
 * Clara and Hanna on duty right now), and in `Aftermath` the cancelled
 * Turniertag's shifts are cancelled too. Every write is a Staffing Action
 * dispatched as `staffing:showcase-seed`; accepted assignments make
 * Admission issue crew badges (`AssignmentAccepted`).
 *
 * Two attributions need a person and the seed has no organiser account of
 * the brand to use (the orga people on staging are real): the **crew lead**
 * is the bulk member {@see self::LEAD_MEMBER}, who also works shifts. A lead's
 * assignment, confirmation, decline and release, the Orga-Tisch reservation
 * and the saved plan views are attributed to them. A give-back is
 * `ReleaseAssignment` attributed to the holder, which is exactly what
 * `GiveBackShift` does — that Action itself only lets the holder in a console
 * scope through, never a system actor.
 *
 * The rosters only name members who existed at the time: Archiv uses
 * members up to 024, Rückblick up to 126. Two thirds of the members are
 * listed (`ShowcasePeopleSeeder::memberVisibility()`), so the public crew
 * section has people to show.
 */
final class ShowcaseCrew
{
    /** The crew lead: `demo-member-005`. */
    public const int LEAD_MEMBER = 5;

    /**
     * @var list<array{name: string, area: string, approval: bool}>
     */
    public const array TEAMS = [
        ['name' => 'Einlass', 'area' => 'Eingang', 'approval' => false],
        ['name' => 'Bar', 'area' => 'Gastro', 'approval' => true],
        ['name' => 'Technik', 'area' => 'Technik', 'approval' => true],
        ['name' => 'Turnierleitung', 'area' => 'Turniere', 'approval' => true],
        ['name' => 'Auf- und Abbau', 'area' => 'Logistik', 'approval' => false],
    ];

    /** Where a fill's last step happens: in `Entries` (default) or during the event (`Live`). */
    private const string DURING_EVENT = 'live';

    public static function lead(ShowcaseContext $context): User
    {
        return $context->members()->get(self::LEAD_MEMBER - 1)
            ?? throw new LogicException('The showcase crew lead (member '.self::LEAD_MEMBER.') was not seeded.');
    }

    public function seed(ShowcasePhase $phase, ShowcaseEvent $event, ShowcaseContext $context): void
    {
        if (! self::staffs($event->stage)) {
            return;
        }

        match ($phase) {
            ShowcasePhase::Floor => $this->teams($event, $context),
            ShowcasePhase::Catalogue => $this->shifts($event, $context),
            ShowcasePhase::Entries => $this->entries($event, $context),
            ShowcasePhase::Live => $this->people($event, $context, during: self::DURING_EVENT),
            ShowcasePhase::Aftermath => $this->cancelWithEvent($event, $context),
            default => null,
        };
    }

    /**
     * The crew list (#661) on top of the shifts: who leads and who deputises
     * in a team, and two people on the list with no team and no shift, the way
     * a small event keeps its crew. Names are member numbers, as in the
     * roster; the functions are the free text a lead would type.
     *
     * @var list<array{0: int, 1: string|null, 2: string|null}> member, team, function
     */
    public const array CREW_LIST = [
        [self::LEAD_MEMBER, 'Einlass', 'Leitung'],
        [10, 'Auf- und Abbau', 'Leitung'],
        [11, 'Auf- und Abbau', 'Vertreter'],
        [12, 'Auf- und Abbau', 'Mitglied'],
        [20, null, null],
        [21, null, null],
    ];

    /** The shifts' people, then the crew list; the cancelled event keeps no list of its own. */
    private function entries(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $this->people($event, $context, during: null);

        if ($event->stage !== ShowcaseStage::Cancelled) {
            $context->clock()->at($event->spread(ShowcasePhase::Entries, 0, 1), fn () => $this->crewList($event, $context));
        }
    }

    private function crewList(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $summary = $this->summary($event, $context);

        if ($summary === null) {
            return;
        }

        $teams = Team::query()->where('event_id', $event->event->getKey())->get()->keyBy('name');
        $lead = (string) self::lead($context)->getKey();
        $staffing = $context->as('staffing');

        foreach (self::CREW_LIST as [$who, $teamName, $function]) {
            try {
                /** @var CrewMember $member */
                $member = $staffing->dispatch(AddCrewMember::class, $summary, (string) $this->person($who, $context)->getKey(), $lead);
            } catch (NotABrandMember $exception) {
                $context->note("  Crew {$event->event->slug}: member {$who} skipped ({$exception->getMessage()}).");

                continue;
            }

            $team = $teamName === null ? null : $teams->get($teamName);

            if ($team !== null) {
                $staffing->dispatch(SetCrewTeamFunction::class, $member, $team, $function, $lead);
            }
        }
    }

    /** The stages with a crew: every one but Ankündigung, which is too far ahead. */
    public static function staffs(ShowcaseStage $stage): bool
    {
        return $stage !== ShowcaseStage::Announced;
    }

    /**
     * The shifts of a stage. `day` counts from the first event day (−1 is
     * the build-up day before), `start` is the event's wall clock; a shift
     * with `now` instead starts that many hours from the real now, rounded
     * down to the hour (the live edition's shifts on duty). A role's `fill`
     * names who (`clara`, `hanna`, `lead` or a member number), the state the
     * assignment ends in and, optionally, that its last step happens during
     * the event.
     *
     * @return list<array{team: string, title: string, day?: int, start?: string, now?: int, hours: int, published?: bool, cancel?: bool, roles: list<array{name: string, headcount: int, fill: list<array{0: string|int, 1: string, 2?: string}>}>}>
     */
    public static function roster(ShowcaseStage $stage): array
    {
        return match ($stage) {
            ShowcaseStage::Presale => [
                ['team' => 'Auf- und Abbau', 'title' => 'Aufbau', 'day' => -1, 'start' => '14:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Helfer', 'headcount' => 6, 'fill' => [[10, 'accepted'], [11, 'accepted'], [12, 'accepted'], ['clara', 'given_back']]],
                    ['name' => 'Strom und Netz', 'headcount' => 1, 'fill' => [[13, 'accepted']]],
                ]],
                ['team' => 'Auf- und Abbau', 'title' => 'Abbau', 'day' => 2, 'start' => '18:00', 'hours' => 5, 'published' => false, 'roles' => [
                    ['name' => 'Helfer', 'headcount' => 8, 'fill' => []],
                ]],
                ['team' => 'Einlass', 'title' => 'Einlass Freitag', 'day' => 0, 'start' => '08:00', 'hours' => 6, 'roles' => [
                    ['name' => 'Scanner', 'headcount' => 3, 'fill' => [['lead', 'accepted'], [14, 'accepted']]],
                    ['name' => 'Kasse', 'headcount' => 1, 'fill' => [[15, 'accepted']]],
                ]],
                ['team' => 'Einlass', 'title' => 'Einlass Samstag', 'day' => 1, 'start' => '10:00', 'hours' => 6, 'roles' => [
                    ['name' => 'Scanner', 'headcount' => 2, 'fill' => [['clara', 'accepted'], [17, 'accepted']]],
                ]],
                ['team' => 'Einlass', 'title' => 'Infopoint Samstag', 'day' => 1, 'start' => '14:00', 'hours' => 6, 'roles' => [
                    ['name' => 'Infopoint', 'headcount' => 2, 'fill' => []],
                ]],
                ['team' => 'Bar', 'title' => 'Kaffeebar Freitag', 'day' => 0, 'start' => '10:00', 'hours' => 6, 'roles' => [
                    ['name' => 'Theke', 'headcount' => 2, 'fill' => [[18, 'accepted'], [19, 'offered']]],
                    ['name' => 'Kasse', 'headcount' => 1, 'fill' => [[20, 'declined']]],
                ]],
                ['team' => 'Bar', 'title' => 'Kaffeebar Samstag', 'day' => 1, 'start' => '10:00', 'hours' => 6, 'roles' => [
                    ['name' => 'Theke', 'headcount' => 2, 'fill' => [[21, 'offered']]],
                ]],
                ['team' => 'Bar', 'title' => 'Nachtbar', 'day' => 1, 'start' => '22:00', 'hours' => 6, 'cancel' => true, 'roles' => [
                    ['name' => 'Theke', 'headcount' => 2, 'fill' => [[22, 'accepted']]],
                ]],
                ['team' => 'Technik', 'title' => 'Netzwerk-Aufbau', 'day' => -1, 'start' => '16:00', 'hours' => 6, 'roles' => [
                    ['name' => 'Netzwerk', 'headcount' => 2, 'fill' => [[23, 'assigned'], [24, 'assigned']]],
                ]],
                ['team' => 'Technik', 'title' => 'Technik-Bereitschaft Samstag', 'day' => 1, 'start' => '10:00', 'hours' => 12, 'roles' => [
                    ['name' => 'Support', 'headcount' => 2, 'fill' => [[25, 'released']]],
                ]],
                ['team' => 'Turnierleitung', 'title' => 'Turnierleitung Samstag', 'day' => 1, 'start' => '10:00', 'hours' => 10, 'roles' => [
                    ['name' => 'Turnierleitung', 'headcount' => 2, 'fill' => [[26, 'assigned']]],
                    ['name' => 'Schiedsrichter', 'headcount' => 2, 'fill' => [[27, 'accepted'], [28, 'offered']]],
                ]],
            ],
            ShowcaseStage::Live => [
                ['team' => 'Auf- und Abbau', 'title' => 'Aufbau', 'day' => -1, 'start' => '14:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Helfer', 'headcount' => 4, 'fill' => [[30, 'accepted'], [31, 'accepted'], [32, 'accepted'], [33, 'accepted']]],
                ]],
                ['team' => 'Einlass', 'title' => 'Einlass Tag 1', 'day' => 0, 'start' => '08:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Scanner', 'headcount' => 3, 'fill' => [[34, 'accepted'], [35, 'accepted'], [36, 'accepted']]],
                ]],
                ['team' => 'Einlass', 'title' => 'Einlass', 'now' => -1, 'hours' => 6, 'roles' => [
                    ['name' => 'Scanner', 'headcount' => 2, 'fill' => [['hanna', 'accepted'], [37, 'accepted']]],
                    ['name' => 'Schichtleitung', 'headcount' => 1, 'fill' => [['lead', 'accepted']]],
                ]],
                ['team' => 'Einlass', 'title' => 'Infopoint', 'now' => -1, 'hours' => 4, 'roles' => [
                    ['name' => 'Infopoint', 'headcount' => 2, 'fill' => [['clara', 'accepted'], [38, 'accepted']]],
                ]],
                ['team' => 'Bar', 'title' => 'Kaffeebar Tag 1', 'day' => 0, 'start' => '10:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Theke', 'headcount' => 2, 'fill' => [[39, 'accepted'], [40, 'accepted']]],
                ]],
                ['team' => 'Bar', 'title' => 'Kaffeebar Tag 3', 'day' => 2, 'start' => '10:00', 'hours' => 6, 'roles' => [
                    ['name' => 'Theke', 'headcount' => 2, 'fill' => [[41, 'given_back', self::DURING_EVENT], [42, 'accepted']]],
                    ['name' => 'Kasse', 'headcount' => 1, 'fill' => [[43, 'offered']]],
                ]],
                ['team' => 'Technik', 'title' => 'Technik-Bereitschaft', 'day' => 1, 'start' => '08:00', 'hours' => 14, 'roles' => [
                    ['name' => 'Support', 'headcount' => 2, 'fill' => [[44, 'released', self::DURING_EVENT], [45, 'assigned']]],
                ]],
                ['team' => 'Turnierleitung', 'title' => 'Turnierleitung Tag 2', 'day' => 1, 'start' => '10:00', 'hours' => 10, 'roles' => [
                    ['name' => 'Turnierleitung', 'headcount' => 2, 'fill' => [[46, 'assigned'], [47, 'assigned']]],
                    ['name' => 'Schiedsrichter', 'headcount' => 2, 'fill' => [[48, 'accepted'], [49, 'declined']]],
                ]],
                ['team' => 'Auf- und Abbau', 'title' => 'Abbau', 'day' => 2, 'start' => '18:00', 'hours' => 4, 'roles' => [
                    ['name' => 'Helfer', 'headcount' => 6, 'fill' => [[50, 'accepted'], [51, 'accepted']]],
                ]],
            ],
            ShowcaseStage::Concluded => [
                ['team' => 'Auf- und Abbau', 'title' => 'Aufbau', 'day' => -1, 'start' => '14:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Helfer', 'headcount' => 4, 'fill' => [[60, 'accepted'], [61, 'accepted'], [62, 'accepted'], [63, 'accepted']]],
                ]],
                ['team' => 'Einlass', 'title' => 'Einlass Tag 1', 'day' => 0, 'start' => '08:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Scanner', 'headcount' => 3, 'fill' => [['lead', 'accepted'], [64, 'accepted'], ['clara', 'accepted']]],
                ]],
                ['team' => 'Bar', 'title' => 'Kaffeebar Tag 1', 'day' => 0, 'start' => '10:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Theke', 'headcount' => 2, 'fill' => [[65, 'accepted'], [66, 'accepted']]],
                ]],
                ['team' => 'Bar', 'title' => 'Kaffeebar Tag 2', 'day' => 1, 'start' => '10:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Theke', 'headcount' => 2, 'fill' => [[67, 'accepted'], [68, 'released', self::DURING_EVENT]]],
                ]],
                ['team' => 'Technik', 'title' => 'Technik Tag 1', 'day' => 0, 'start' => '08:00', 'hours' => 12, 'roles' => [
                    ['name' => 'Support', 'headcount' => 2, 'fill' => [[69, 'assigned'], [70, 'assigned']]],
                ]],
                ['team' => 'Turnierleitung', 'title' => 'Turnierleitung Tag 2', 'day' => 1, 'start' => '10:00', 'hours' => 10, 'roles' => [
                    ['name' => 'Turnierleitung', 'headcount' => 2, 'fill' => [[71, 'assigned'], [72, 'assigned']]],
                ]],
                ['team' => 'Auf- und Abbau', 'title' => 'Abbau', 'day' => 2, 'start' => '18:00', 'hours' => 4, 'roles' => [
                    ['name' => 'Helfer', 'headcount' => 4, 'fill' => [[73, 'accepted'], [74, 'accepted'], [75, 'accepted']]],
                ]],
            ],
            ShowcaseStage::Archived => [
                ['team' => 'Auf- und Abbau', 'title' => 'Aufbau', 'day' => -1, 'start' => '14:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Helfer', 'headcount' => 4, 'fill' => [[8, 'accepted'], [9, 'accepted'], [10, 'accepted']]],
                ]],
                ['team' => 'Einlass', 'title' => 'Einlass', 'day' => 0, 'start' => '08:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Scanner', 'headcount' => 2, 'fill' => [['lead', 'accepted'], [6, 'accepted']]],
                ]],
                ['team' => 'Bar', 'title' => 'Kaffeebar', 'day' => 1, 'start' => '10:00', 'hours' => 8, 'roles' => [
                    ['name' => 'Theke', 'headcount' => 2, 'fill' => [[11, 'accepted'], [12, 'accepted']]],
                ]],
            ],
            ShowcaseStage::Cancelled => [
                ['team' => 'Einlass', 'title' => 'Einlass', 'day' => 0, 'start' => '08:00', 'hours' => 6, 'roles' => [
                    ['name' => 'Scanner', 'headcount' => 2, 'fill' => [[80, 'accepted'], [81, 'accepted']]],
                ]],
                ['team' => 'Turnierleitung', 'title' => 'Turnierleitung', 'day' => 0, 'start' => '10:00', 'hours' => 12, 'roles' => [
                    ['name' => 'Turnierleitung', 'headcount' => 2, 'fill' => [['lead', 'assigned']]],
                ]],
            ],
            ShowcaseStage::Planning, ShowcaseStage::Announced => [],
        };
    }

    private function teams(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $summary = $this->summary($event, $context);

        if ($summary === null) {
            return;
        }

        $existing = Team::query()->where('event_id', $event->event->getKey())->pluck('name')->all();

        foreach (self::TEAMS as $team) {
            if (! in_array($team['name'], $existing, true)) {
                $context->as('staffing')->dispatch(CreateTeam::class, $summary, $team['name'], $team['area'], $team['approval']);
            }
        }
    }

    private function shifts(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        $summary = $this->summary($event, $context);

        if ($summary === null) {
            return;
        }

        $teams = Team::query()->where('event_id', $event->event->getKey())->get()->keyBy('name');

        foreach (self::roster($event->stage) as $definition) {
            $team = $teams->get($definition['team']);

            if ($team === null || $this->shiftOf($team, $definition['title']) !== null) {
                continue;
            }

            [$startsAt, $endsAt] = $this->window($event, $context, $definition);

            try {
                /** @var Shift $shift */
                $shift = $context->as('staffing')->dispatch(CreateShift::class, $summary, $team, new ShiftInput(
                    teamId: $team->getKey(),
                    title: $definition['title'],
                    startsAt: $startsAt->format('Y-m-d\TH:i:s'),
                    endsAt: $endsAt->format('Y-m-d\TH:i:s'),
                    roles: array_map(static fn (array $role): ShiftRoleInput => new ShiftRoleInput(
                        id: null,
                        name: $role['name'],
                        admissionRole: 'crew',
                        requiredHeadcount: $role['headcount'],
                    ), $definition['roles']),
                ));
            } catch (ShiftOutsideEventSpan $exception) {
                $context->note("  Crew {$event->event->slug}: shift {$definition['title']} skipped ({$exception->getMessage()}).");

                continue;
            }

            if ($definition['published'] ?? true) {
                $context->as('staffing')->dispatch(PublishShift::class, $shift, null);
            }
        }
    }

    /**
     * The people on the shifts: in `Entries` every fill up to its state
     * (except the steps that happen during the event), in `Live` those
     * steps. Cancellable shifts are cancelled once they are filled.
     */
    private function people(ShowcaseEvent $event, ShowcaseContext $context, ?string $during): void
    {
        $teams = Team::query()->where('event_id', $event->event->getKey())->get()->keyBy('name');
        $steps = [];

        foreach (self::roster($event->stage) as $definition) {
            $team = $teams->get($definition['team']);
            $shift = $team === null ? null : $this->shiftOf($team, $definition['title']);

            if ($shift === null) {
                continue;
            }

            foreach ($definition['roles'] as $roleDefinition) {
                $role = ShiftRole::query()->where('shift_id', $shift->getKey())->where('name', $roleDefinition['name'])->first();

                foreach ($role === null ? [] : $roleDefinition['fill'] as $fill) {
                    $steps[] = [$role, $fill];
                }
            }

            if ($during === null && ($definition['cancel'] ?? false)) {
                $steps[] = [$shift, null];
            }
        }

        $phase = $during === null ? ShowcasePhase::Entries : ShowcasePhase::Live;
        $count = count($steps);

        foreach ($steps as $index => [$subject, $fill]) {
            $context->clock()->at($event->spread($phase, $index, $count), function () use ($subject, $fill, $during, $event, $context): void {
                if ($subject instanceof Shift) {
                    $context->as('staffing')->dispatch(CancelShift::class, $subject, (string) self::lead($context)->getKey());

                    return;
                }

                /** @var array{0: string|int, 1: string, 2?: string} $fill */
                $this->fill($subject, $fill, $during, $event, $context);
            });
        }
    }

    /**
     * @param  array{0: string|int, 1: string, 2?: string}  $fill
     */
    private function fill(ShiftRole $role, array $fill, ?string $during, ShowcaseEvent $event, ShowcaseContext $context): void
    {
        [$who, $state] = $fill;
        $lastStepDuringEvent = ($fill[2] ?? null) === self::DURING_EVENT;
        $person = $this->person($who, $context);
        $personId = (string) $person->getKey();
        $lead = (string) self::lead($context)->getKey();
        $staffing = $context->as('staffing');

        try {
            if ($during === null) {
                $assignment = $this->assignmentOf($role, $personId);

                if ($assignment === null) {
                    /** @var Assignment $assignment */
                    $assignment = $state === 'assigned'
                        ? $staffing->dispatch(AssignShiftRole::class, $role, $personId, $lead)
                        : $staffing->dispatch(ClaimShiftRole::class, $role, $personId);

                    match (true) {
                        $state === 'offered' => null,
                        $state === 'declined' => $staffing->dispatch(DeclineAssignment::class, $assignment, $lead),
                        $assignment->state === AssignmentState::Offered => $staffing->dispatch(ConfirmAssignment::class, $assignment, $lead),
                        default => null,
                    };
                }

                if ($lastStepDuringEvent) {
                    return;
                }
            } elseif (! $lastStepDuringEvent) {
                return;
            }

            $accepted = $this->assignmentOf($role, $personId);

            if ($accepted === null || $accepted->state !== AssignmentState::Accepted) {
                return;
            }

            match ($state) {
                'released' => $staffing->dispatch(ReleaseAssignment::class, $accepted, 'released', $lead),
                // `GiveBackShift`'s body: the holder's own release.
                'given_back' => $staffing->dispatch(ReleaseAssignment::class, $accepted, 'released', $personId),
                default => null,
            };
        } catch (ShiftRoleUnavailableException|StaffingRefused|NotABrandMember $exception) {
            $context->note("  Crew {$event->event->slug}: {$role->name} for {$person->username} skipped ({$exception->getMessage()}).");
        }
    }

    /**
     * The cancelled Turniertag (after `Close`): its shifts are cancelled
     * with it, every assignment released as `shift_cancelled`.
     */
    private function cancelWithEvent(ShowcaseEvent $event, ShowcaseContext $context): void
    {
        if ($event->stage !== ShowcaseStage::Cancelled) {
            return;
        }

        Shift::query()
            ->where('event_id', $event->event->getKey())
            ->whereNull('cancelled_at')
            ->orderBy('starts_at')
            ->get()
            ->each(fn (Shift $shift) => $context->as('staffing')->dispatch(CancelShift::class, $shift, (string) self::lead($context)->getKey()));
    }

    /**
     * @param  array{day?: int, start?: string, now?: int, hours: int}  $definition
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} wall clocks in the event's zone
     */
    private function window(ShowcaseEvent $event, ShowcaseContext $context, array $definition): array
    {
        $startsAt = isset($definition['now'])
            ? $context->clock()->realNow()->setTimezone(ShowcaseStage::TIMEZONE)->startOfHour()->addHours($definition['now'])
            : $event->startsAt()->setTimezone(ShowcaseStage::TIMEZONE)->startOfDay()
                ->addDays($definition['day'] ?? 0)
                ->setTimeFromTimeString($definition['start'] ?? '10:00');

        return [$startsAt, $startsAt->addHours($definition['hours'])];
    }

    private function summary(ShowcaseEvent $event, ShowcaseContext $context): ?EventSummary
    {
        $summary = EventSummary::query()->where('event_id', $event->event->getKey())->first();

        if ($summary === null) {
            $context->note("  Crew {$event->event->slug}: skipped, Staffing has no summary of the event.");
        }

        return $summary;
    }

    private function shiftOf(Team $team, string $title): ?Shift
    {
        return Shift::query()->where('team_id', $team->getKey())->where('title', $title)->first();
    }

    private function assignmentOf(ShiftRole $role, string $userId): ?Assignment
    {
        return Assignment::query()
            ->where('shift_role_id', $role->getKey())
            ->where('user_id', $userId)
            ->latest('created_at')
            ->first();
    }

    private function person(string|int $who, ShowcaseContext $context): User
    {
        return match ($who) {
            'clara' => $context->persona(Persona::Clara),
            'hanna' => $context->persona(Persona::Hanna),
            'lead' => self::lead($context),
            default => $context->members()->get((int) $who - 1)
                ?? throw new LogicException("The showcase member [{$who}] was not seeded."),
        };
    }
}
