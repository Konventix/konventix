<?php

declare(strict_types=1);

namespace Konventix\Staffing\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventStartUndone;
use Konventix\Event\Events\EventUnpublished;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Platform\Audience\CrewRoster;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Staffing\Audience\StaffingCrewRoster;
use Konventix\Staffing\Audience\StaffingEventAudience;
use Konventix\Staffing\Console\BackfillCrewListCommand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\AssignmentAccepted;
use Konventix\Staffing\Events\AssignmentReleased;
use Konventix\Staffing\Events\CrewMemberAdded;
use Konventix\Staffing\Events\CrewMemberRemoved;
use Konventix\Staffing\Events\ShiftCancelled;
use Konventix\Staffing\Events\ShiftChanged;
use Konventix\Staffing\Events\ShiftPublished;
use Konventix\Staffing\Gdpr\StaffingGdprHandler;
use Konventix\Staffing\Listeners\ForgetCrewSectionCache;
use Konventix\Staffing\Listeners\MoveStaffingDataOnAccountsMerged;
use Konventix\Staffing\Listeners\ProjectEventSummary;
use Konventix\Staffing\Listeners\ProjectStafferMembership;
use Konventix\Staffing\Listeners\ProjectStafferProfile;
use Konventix\Staffing\Public\CrewSection;
use Konventix\Staffing\Queries\StaffingEventsQuery;
use Konventix\Staffing\Search\CrewSearchSource;
use Konventix\Staffing\Search\ShiftSearchSource;
use Konventix\Staffing\Search\TeamSearchSource;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class StaffingServiceProvider extends ModuleServiceProvider
{
    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'staffing';
    }

    /**
     * `parent::boot()` first; the crew list backfill (#661) is the one thing
     * the base class has no hook for.
     */
    public function boot(): void
    {
        parent::boot();

        $this->commands([BackfillCrewListCommand::class]);
    }

    /**
     * ADR-0045, design §5: two starting points per brand. The lead runs the
     * roster — teams, roles, shifts and other people's assignments; the
     * helper sees the roster and claims or gives back their own shifts
     * (D-STF-01). Platform appends console entry (`platform.access-admin`)
     * to both on materialisation (#163 D-CON-06).
     *
     * Staffing is gateable, so the set waits for activation rather than
     * arriving with the brand (ADR-0063).
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of('staffing.lead', 'Staffing Lead', ...Permission::cases()),
            DefaultRole::of('staffing.helper', 'Helper', Permission::ViewRoster, Permission::ClaimOwnShifts),
        ];
    }

    /**
     * Staffing's part of the event audience (D-AUD-01): accepted shifts count.
     */
    protected function registerBindings(): void
    {
        // D-AUD-01: Platform's EventAudience asks every tagged contributor.
        $this->app->tag([StaffingEventAudience::class], EventAudience::TAG);

        // #661: Admission asks whether a person is crew now before it acts on a crew event.
        $this->app->bind(CrewRoster::class, StaffingCrewRoster::class);
    }

    /**
     * Teams, shifts and crew members in the console search (#677, D-SRC-09),
     * each read through the finder Query of its own page.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new TeamSearchSource);
        $registry->add(new ShiftSearchSource);
        $registry->add(new CrewSearchSource);
    }

    /**
     * The console entry (design §4.5, ADR-0029). Admin entries carry no
     * brand gate — there is no brand on that host — so the entry names the
     * Query of the page it opens (`StaffingEventsQuery`, ADR-0015): whoever
     * may run it sees the entry. With the module off for every brand in scope
     * the chooser answers with the console's "module not enabled" page
     * (`ScopesToOperator::operatorBrandIds()`).
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'staffing',
                label: 'Staffing',
                url: '/admin/staffing',
                icon: 'users-round',
                order: 45,
                query: StaffingEventsQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 's',
            ),
        );
    }

    /**
     * Registered unconditionally although the module is Pennant-gated:
     * whether a brand runs Staffing today has no bearing on rows it wrote
     * yesterday (ADR-0003 — registration is unconditional, activation is not).
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new StaffingGdprHandler);
    }

    /**
     * Staffing's read models of people, memberships and events (design
     * §3.1). This module may not read Identity's or Event's tables
     * (ADR-0004), so these projections are the only path by which any of it
     * arrives.
     *
     * Deliberately **not** gated on the module (Agenda's precedent): a brand
     * that switches Staffing on halfway through planning must find its
     * people and events already here.
     */
    protected function registerListeners(): void
    {
        Event::listen(UserRegistered::class, [ProjectStafferProfile::class, 'handle']);
        Event::listen(UserProfileUpdated::class, [ProjectStafferProfile::class, 'handle']);
        Event::listen(BrandMembershipProfileUpdated::class, [ProjectStafferMembership::class, 'handle']);

        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventDetailsUpdated::class, [ProjectEventSummary::class, 'handleDetailsUpdated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        Event::listen(EventDaysChanged::class, [ProjectEventSummary::class, 'handleDaysChanged']);

        Event::listen(EventAnnounced::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventPublished::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventUnpublished::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventStarted::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventStartUndone::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventConcluded::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventCancelled::class, [ProjectEventSummary::class, 'handleLifecycle']);
        Event::listen(EventArchived::class, [ProjectEventSummary::class, 'handleLifecycle']);

        // The public crew section's cache (#130). Ungated as well: a brand
        // switching the module off and on again must not find a stale list.
        foreach ([AssignmentAccepted::class, AssignmentReleased::class, ShiftPublished::class, ShiftCancelled::class, ShiftChanged::class, CrewMemberAdded::class, CrewMemberRemoved::class] as $rosterEvent) {
            Event::listen($rosterEvent, [ForgetCrewSectionCache::class, 'handleRoster']);
        }

        Event::listen(UserProfileUpdated::class, [ForgetCrewSectionCache::class, 'handleProfileUpdated']);
        Event::listen(BrandMembershipProfileUpdated::class, [ForgetCrewSectionCache::class, 'handleMembershipUpdated']);

        // #285: crew memberships and assignments follow an account merge,
        // inside the merge transaction. Ungated, like the projections above.
        Event::listen(AccountsMerged::class, MoveStaffingDataOnAccountsMerged::class);
    }

    /**
     * The crew section on the event landing page (#130), after the offers
     * and the attendee list. `SlotRegistry::for()` already hides it for a
     * brand with Staffing off; `CrewSection` asks again for the brand it is
     * handed and answers null when nobody can be listed, and the component
     * then renders nothing.
     */
    protected function registerSlots(): void
    {
        $this->app->make(SlotRegistry::class)->add(
            slot: 'event.landing',
            module: 'staffing',
            component: 'staffing/CrewSection',
            props: static fn (array $context): array => [
                'crew' => app(CrewSection::class)->forEvent(
                    (string) $context['eventId'],
                    (string) app(BrandContext::class)->id(),
                    CarbonImmutable::now(),
                )?->toArray(),
            ],
            order: 25,
        );
    }

    /**
     * D-MCP-05 (ADR-0096): the planning half of this module's `/v1` endpoints
     * as MCP tools (#659), and the crew list (#661). A lead's acts only: taking a shift and giving one
     * back are a helper's own and have neither endpoint nor tool.
     *
     * Hints: publishing and cancelling cannot simply be set back (cancelling
     * releases everyone), a decline is final, an update overwrites; a create
     * and an assignment are neither. The two reads that return people carry
     * `personalData`, so a call leaves an `extensibility.mcp.personal-data-read`
     * entry with the person and the client.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_staffing_teams', 'staffing', 'api.v1.staffing.teams.index', 'List the teams of an event'),
            new McpToolSpec('create_staffing_team', 'staffing', 'api.v1.staffing.teams.store', 'Create a team at an event'),
            new McpToolSpec('update_staffing_team', 'staffing', 'api.v1.staffing.teams.update', 'Change a team\'s name, area or approval mode', null, true, true),
            new McpToolSpec('delete_staffing_team', 'staffing', 'api.v1.staffing.teams.destroy', 'Delete a team that has no shifts', null, true, true),
            new McpToolSpec('list_staffing_shifts', 'staffing', 'api.v1.staffing.shifts.index', 'List the shifts of an event with their roles and headcounts'),
            new McpToolSpec('create_staffing_shift', 'staffing', 'api.v1.staffing.shifts.store', 'Create a draft shift with its roles', 'Times are wall-clock in the event\'s timezone. The shift stays invisible to helpers until it is published.'),
            new McpToolSpec('update_staffing_shift', 'staffing', 'api.v1.staffing.shifts.update', 'Change a shift and its roles', 'Send the shift\'s current `version`; a stale one is refused with a 409. A role id keeps that role, a role without one is new, a role left out is removed (refused while people are on it).', true, true),
            new McpToolSpec('publish_staffing_shift', 'staffing', 'api.v1.staffing.shifts.publish', 'Publish a draft shift so helpers can sign up', null, true, true),
            new McpToolSpec('cancel_staffing_shift', 'staffing', 'api.v1.staffing.shifts.cancel', 'Cancel a shift and release everyone on it', null, true, true),
            new McpToolSpec('get_staffing_roster', 'staffing', 'api.v1.staffing.roster.index', 'List the shifts of an event with the people on each role', personalData: true),
            new McpToolSpec('search_staffing_members', 'staffing', 'api.v1.staffing.members.search', 'Search the brand\'s members who can be put on a shift', personalData: true),
            new McpToolSpec('assign_staffing_member', 'staffing', 'api.v1.staffing.roles.assign', 'Put a member on a role of a published shift'),
            new McpToolSpec('confirm_staffing_assignment', 'staffing', 'api.v1.staffing.assignments.confirm', 'Confirm an offered assignment', null, false, true),
            new McpToolSpec('decline_staffing_assignment', 'staffing', 'api.v1.staffing.assignments.decline', 'Turn down an offered assignment', null, true, true),
            new McpToolSpec('release_staffing_assignment', 'staffing', 'api.v1.staffing.assignments.release', 'Take a person off a role', null, true, true),
            new McpToolSpec('get_staffing_crew', 'staffing', 'api.v1.staffing.crew.index', 'The crew list of an event: its teams, and its people with their team and function', 'Everyone on the list has entry to the whole event, whether they were added by hand or hold shifts.', personalData: true, capabilities: ['staffing.view-roster']),
            new McpToolSpec('add_staffing_crew_member', 'staffing', 'api.v1.staffing.crew.store', 'Put a member on the crew list with no team and no shift', 'The person gets a crew ticket for the whole event and is not told. Adding someone already on the list changes nothing.', false, true),
            new McpToolSpec('remove_staffing_crew_member', 'staffing', 'api.v1.staffing.crew.destroy', 'Take a person off the crew list', 'Revokes their crew ticket, also after a check-in, and releases the shifts they hold at the event.', true, true),
            new McpToolSpec('set_staffing_crew_function', 'staffing', 'api.v1.staffing.crew.teams.update', 'Put a crew member in a team and say what they do there', 'The function is free text of at most 60 characters ("Leitung", "Vertreter", "Mitglied" are the usual ones) and gives no rights. Sending it again replaces it; empty clears it.', true, true),
            new McpToolSpec('set_staffing_crew_seat', 'staffing', 'api.v1.staffing.crew.seat.update', 'Give a crew member a seat in a seating category of the event, change it, or take it back', 'Send the category id (resourceTypeId), or null to take the seat back. The person then picks their place in the seat picker; taking the seat back, or removing them from the crew, frees it. Sending the same category again changes nothing.', true, true),
            new McpToolSpec('remove_staffing_crew_from_team', 'staffing', 'api.v1.staffing.crew.teams.destroy', 'Take a crew member out of a team', 'They stay on the crew list. Refused while they still hold a shift of that team.', true, true),
        );
    }
}
