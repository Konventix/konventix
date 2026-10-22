<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Resources\Actions\CreatePlanViewPreset;
use Konventix\Resources\Actions\DeletePlanViewPreset;
use Konventix\Resources\Actions\RenamePlanViewPreset;
use Konventix\Resources\Data\PlanOrganiserViewData;
use Konventix\Resources\Data\PlanViewPresetData;
use Konventix\Resources\Data\PlanViewPresetRenameData;
use Konventix\Resources\Data\PlanViewPresetSaveData;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\PlanViewPreset;
use Konventix\Resources\Queries\EventStationsQuery;
use Konventix\Resources\Queries\PlansViewQuery;
use Konventix\Resources\Queries\PlanViewPresetsQuery;
use Konventix\Resources\Support\PlanConsoleReader;
use Konventix\Resources\Support\PlanOrganiserViewReader;
use Konventix\Resources\Support\SeatAssignmentReader;

/**
 * Operator console: the organiser's plan view (D-RES-02/03/04/06). A read-only
 * page of an event's published plans with their live occupancy, the plan
 * turned to the organiser's point of view — a station, or a saved view — and
 * its chrome-less variant for a projector and for the printer. Open to
 * `view-resources`, not only `manage-plans`: every plan, saved view and
 * occupancy is found through `PlansViewQuery` / `PlanViewPresetsQuery`, and
 * saving, renaming and deleting a view are dispatched (ADR-0015) — the
 * controller decides nothing.
 *
 * The view itself (plan, turn, pan, zoom, saved view, station) lives in the
 * page's URL and in the device's storage; the server never reads it. Names and
 * the registration link on the occupancy follow the editor's rule
 * (`PlanConsoleReader::occupancy()`): the link only for a viewer who may open
 * registrations. Since F3d (D-RES-05) every occupancy this controller answers
 * — the page's, the beamer's, `plan-data` and the poll — also carries each
 * occupant's teams and competition status for the seat overlays; the
 * editor's endpoint does not.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class PlanViewController
{
    /** Registration's permission (its `Permission::ViewRegistrations`); ADR-0004 keeps its enum out of this module. */
    private const string VIEW_REGISTRATIONS = 'registration.view-registrations';

    /**
     * The nav entry: straight to the selected event's plan view when it has
     * a published plan, otherwise the events that do.
     */
    public function events(ActionDispatcher $dispatcher, ConsoleScope $scope, ConsoleSelection $selection, PlanOrganiserViewReader $reader): Response|RedirectResponse
    {
        $plans = $dispatcher->query(PlansViewQuery::class, $scope->brandIds())
            ->whereNotNull('published_at')
            ->get();

        $selected = $selection->eventId();

        if ($selected !== null && $plans->contains('event_id', $selected)) {
            return to_route('admin.events.seating.plan', ['event' => $selected]);
        }

        return Inertia::render('admin/seating/PlanEvents', [
            'events' => $reader->events($plans, $scope->brandNames()),
        ]);
    }

    public function show(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $window, PlanOrganiserViewReader $reader): Response
    {
        return Inertia::render('admin/seating/PlanView', [
            'view' => $this->view($request, $event, $dispatcher, $scope, $window, $reader),
        ]);
    }

    /** The projector and print variant: the same prop, no console chrome. */
    public function beamer(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $window, PlanOrganiserViewReader $reader): Response
    {
        return Inertia::render('admin/seating/PlanBeamer', [
            'view' => $this->view($request, $event, $dispatcher, $scope, $window, $reader),
        ]);
    }

    /**
     * The same prop as JSON, for the places the plan view is embedded in
     * (F3c, D-RES-04): the seat assignment's plan, and the seat locator the
     * admission and competition check-in desks carry. They load it when they
     * are first needed instead of shipping every plan document with a page
     * that is mostly a table. Same Queries, same 403 and 404 as the page.
     */
    public function data(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $window, PlanOrganiserViewReader $reader): JsonResponse
    {
        return response()->json($this->view($request, $event, $dispatcher, $scope, $window, $reader));
    }

    /**
     * Who holds what on one plan, for the poll: the editor's occupancy, behind
     * `view-resources` instead of `manage-plans`, with each occupant's teams
     * and competition status for the seat overlays (F3d, D-RES-05).
     */
    public function occupancy(Request $request, string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope, PlanConsoleReader $reader): JsonResponse
    {
        return response()->json($reader->occupancy(
            $this->findPlan($dispatcher, $scope, $plan),
            $this->mayOpenRegistrations($request),
            withCompetitionEntries: true,
            mayEditGroupNames: $this->mayEditGroupNames($request),
        ));
    }

    public function store(Request $request, string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope): JsonResponse
    {
        $model = $this->findPlan($dispatcher, $scope, $plan);
        $userId = (string) $request->user()?->getKey();

        $preset = $dispatcher->dispatch(
            CreatePlanViewPreset::class,
            $model,
            PlanViewPresetSaveData::validateAndCreate($request->all()),
            $userId,
        );

        return response()->json(PlanViewPresetData::ofPreset($preset, $userId), 201);
    }

    public function update(Request $request, string $preset, ActionDispatcher $dispatcher, ConsoleScope $scope): JsonResponse
    {
        $model = $this->findPreset($dispatcher, $scope, $preset);

        $renamed = $dispatcher->dispatch(
            RenamePlanViewPreset::class,
            $model,
            PlanViewPresetRenameData::validateAndCreate($request->all()),
        );

        return response()->json(PlanViewPresetData::ofPreset($renamed, (string) $request->user()?->getKey()));
    }

    public function destroy(string $preset, ActionDispatcher $dispatcher, ConsoleScope $scope): HttpResponse
    {
        $dispatcher->dispatch(DeletePlanViewPreset::class, $this->findPreset($dispatcher, $scope, $preset));

        return response()->noContent();
    }

    /**
     * The event's published plans (tab order), their saved views, the
     * stations on offer and the occupancy of the plan the URL names — the
     * first one when it names none, or one that is not the event's.
     */
    private function view(Request $request, string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, SeatAssignmentReader $window, PlanOrganiserViewReader $reader): PlanOrganiserViewData
    {
        // The Query first: no `view-resources` is a 403 before the event lookup.
        $plans = $dispatcher->query(PlansViewQuery::class, $scope->brandIds())
            ->where('event_id', $event)
            ->whereNotNull('published_at')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $eventWindow = $window->window($event, $scope->brandIds());

        $presets = $dispatcher->query(PlanViewPresetsQuery::class, $scope->brandIds())
            ->whereIn('plan_id', $plans->modelKeys())
            ->get();

        $stations = $dispatcher->query(EventStationsQuery::class, $scope->brandIds(), $event, null, true)
            ->whereIn('plan_id', $plans->modelKeys())
            ->get();

        $user = $request->user();
        $actor = Actor::fromPrincipal($user ?? abort(403));
        $selected = $request->query('plan');

        return $reader->build(
            window: $eventWindow,
            plans: $plans,
            presets: $presets,
            stations: $stations,
            selectedPlanId: is_string($selected) ? $selected : null,
            viewerId: (string) $user->getKey(),
            canManagePresets: $actor->can(Permission::ManagePlans),
            mayOpenRegistrations: $actor->can(self::VIEW_REGISTRATIONS),
            mayEditGroupNames: $actor->can(Permission::BookOnBehalf),
        );
    }

    /** 404 for a plan outside the console scope; 403 without `view-resources`. */
    private function findPlan(ActionDispatcher $dispatcher, ConsoleScope $scope, string $plan): Plan
    {
        /** @var Plan */
        return $dispatcher->query(PlansViewQuery::class, $scope->brandIds())->findOrFail($plan);
    }

    /** 404 for a saved view outside the console scope; 403 without `view-resources`. */
    private function findPreset(ActionDispatcher $dispatcher, ConsoleScope $scope, string $preset): PlanViewPreset
    {
        /** @var PlanViewPreset */
        return $dispatcher->query(PlanViewPresetsQuery::class, $scope->brandIds())->findOrFail($preset);
    }

    /** Whether the person may edit a row ticket's group name (`book-on-behalf`): decides the details panel's edit. */
    private function mayEditGroupNames(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && Actor::fromPrincipal($user)->can(Permission::BookOnBehalf);
    }

    /** Whether the person may open a registration: decides the occupancy's registration links. */
    private function mayOpenRegistrations(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && Actor::fromPrincipal($user)->can(self::VIEW_REGISTRATIONS);
    }
}
