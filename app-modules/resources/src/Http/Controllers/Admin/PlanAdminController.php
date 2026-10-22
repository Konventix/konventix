<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Resources\Actions\ChangePlanVenue;
use Konventix\Resources\Actions\CreatePlan;
use Konventix\Resources\Actions\ExportPlan;
use Konventix\Resources\Actions\ImportPlan;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\ReleaseOperatorReservation;
use Konventix\Resources\Actions\ReservePlaceForOperator;
use Konventix\Resources\Actions\SavePlan;
use Konventix\Resources\Actions\UnpublishPlan;
use Konventix\Resources\Data\PlanConflictData;
use Konventix\Resources\Data\PlanData;
use Konventix\Resources\Data\PlanEditorData;
use Konventix\Resources\Data\PlanRowData;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Data\PlanViewData;
use Konventix\Resources\Enums\PlanVersionSource;
use Konventix\Resources\Exceptions\PlanConflictException;
use Konventix\Resources\Exceptions\PlanStaleException;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Planning\ValidatePlan;
use Konventix\Resources\Queries\PlanForExportQuery;
use Konventix\Resources\Queries\PlansAdminQuery;
use Konventix\Resources\Support\PlanConsoleReader;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Operator console: hall plans (design §8.2). This half is the index and
 * the endpoints around a plan — create, publish, unpublish, export, import,
 * occupancy, operator reservations, and the editor (`edit`, `update`,
 * `validate`, design §8.3).
 *
 * Runs on the admin host with no brand in context (ADR-0029). Every plan is
 * found through `PlansAdminQuery` (or `PlanForExportQuery` for the download)
 * and every write is dispatched (ADR-0015): the controller decides nothing.
 * The page furniture that hangs off a proven plan comes from
 * `PlanConsoleReader`. Booking writes go only through the booking Actions
 * (§10); this class never touches `resource_bookings` directly.
 */
#[ConsoleSelectionClass(SelectionClass::EventBound)]
class PlanAdminController
{
    use HasDataTableQuery;

    /** Registration's permission (its `Permission::ViewRegistrations`); ADR-0004 keeps its enum out of this module. */
    private const string VIEW_REGISTRATIONS = 'registration.view-registrations';

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, PlanConsoleReader $reader): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'version', 'published_at', 'created_at'], default: 'name');
        // D-SEL-01: brand and event default from the console selection, `all`
        // clears one, an explicit value wins.
        $filters = [
            'brand' => $this->resolveBrandFilter($request),
        ];
        $filters['event'] = $this->resolveEventFilter($request, $filters['brand']);

        // #451: the console scope bounds every read — an explicit ?brand= of
        // a stranger's brand finds nothing instead of listing their plans.
        $plans = $this->plans($dispatcher, $scope)
            ->when($request->filled('search'), function ($query) use ($request): void {
                $query->where('name', 'ilike', '%'.$request->string('search')->trim().'%');
            })
            ->when($filters['brand'] !== null, fn ($query) => $query->forBrand($filters['brand']))
            ->when($filters['event'] !== null, fn ($query) => $query->where('event_id', $filters['event']))
            ->orderBy($sort['column'], $sort['direction'])
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();

        $figures = $reader->listFigures($plans->getCollection(), $scope->brandIds());

        return Inertia::render('admin/plans/Index', [
            'plans' => $plans->through(fn (Plan $plan): array => (new PlanRowData(
                id: (string) $plan->getKey(),
                name: $plan->name,
                eventName: $figures['eventNames'][$plan->event_id] ?? $plan->event_id,
                floorLabel: $plan->floor_label,
                places: (int) ($figures['placeCounts'][$plan->getKey()] ?? 0),
                version: $plan->version,
                publishedAt: $plan->published_at?->toIso8601String(),
            ))->toArray()),
            'brands' => $this->brandOptions(),
            'events' => $reader->eventOptions($scope->brandIds()),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $this->plans($dispatcher, $scope);

        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];

        $dispatcher->dispatch(
            CreatePlan::class,
            $brandId,
            PlanData::validateAndCreate($request->all()),
            $request->user()?->getKey(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Plan created.')]);

        return to_route('admin.plans.index');
    }

    /**
     * The editor (design §8.3). Categories and occupancy travel with the
     * page so the inspector has something to show before the first save;
     * the page refreshes occupancy through the `occupancy` action after a
     * reservation.
     */
    public function edit(Request $request, string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope, PlanConsoleReader $reader): Response
    {
        $plan = $this->find($dispatcher, $scope, $plan);

        return Inertia::render('admin/plans/Edit', [
            'editor' => new PlanEditorData(
                plan: new PlanViewData(
                    id: $plan->getKey(),
                    name: $plan->name,
                    floorLabel: $plan->floor_label,
                    widthMm: $plan->width_mm,
                    heightMm: $plan->height_mm,
                    background: $plan->background,
                    document: $plan->document,
                ),
                eventId: $plan->event_id,
                version: $plan->version,
                snapStep: $plan->snap_step,
                unitDisplay: $plan->unit_display,
                publishedAt: $plan->published_at?->toIso8601String(),
                canReserve: $dispatcher->can(ReservePlaceForOperator::class, $plan),
                categories: $reader->categories($plan),
                occupancy: $reader->occupancy($plan, $this->mayOpenRegistrations($request)),
                venueId: $plan->venue_id,
                venues: $reader->venueOptions($plan),
                rowStates: $reader->rowStates($plan, $this->mayOpenRegistrations($request)),
            ),
        ]);
    }

    /**
     * The header edit's venue (#378): one of the event's venues, or none.
     * The Action validates membership and carries the venue onto the places.
     */
    public function venue(Request $request, string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->find($dispatcher, $scope, $plan);

        $validated = $request->validate(['venueId' => ['present', 'nullable', 'ulid']]);

        $dispatcher->dispatch(ChangePlanVenue::class, $model, $validated['venueId']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Plan venue changed.')]);

        return back();
    }

    /**
     * The editor's save (design §6.1): 409 `{ currentVersion }` when the
     * version moved, 422 `{ conflicts }` when an occupied place would be
     * deleted, recategorised or blocked without a resolution, 200 with the
     * result otherwise. Data validation answers the framework's 422.
     *
     * The version pre-check keeps §6.1's order on the HTTP surface (stale
     * before invalid); `SavePlan` re-checks under its row lock, which is
     * the check that counts. The conflict list is mirrored under
     * `errors.conflicts` because Inertia's `useHttp` hands a 422's `errors`
     * key to `onError` and nothing else of the body.
     */
    public function update(Request $request, string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope): JsonResponse
    {
        $plan = $this->find($dispatcher, $scope, $plan);

        if ($request->integer('expectedVersion', -1) !== $plan->version) {
            return response()->json(['currentVersion' => $plan->version], 409);
        }

        $data = PlanSaveData::validateAndCreate($request->all());

        try {
            $result = $dispatcher->dispatch(SavePlan::class, $plan, $data, $request->user()?->getKey(), PlanVersionSource::Editor);
        } catch (PlanStaleException $exception) {
            return response()->json(['currentVersion' => $exception->currentVersion], 409);
        } catch (PlanConflictException $exception) {
            $conflicts = array_map(
                fn (PlanConflictData $conflict): array => $conflict->toArray(),
                $exception->conflicts,
            );

            return response()->json(['conflicts' => $conflicts, 'errors' => ['conflicts' => $conflicts]], 422);
        }

        return response()->json($result);
    }

    /**
     * The dry run behind the editor's "Check" button: the same pipeline
     * without step 6, answering the conflict and warning lists as data.
     */
    public function validate(Request $request, string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope, ValidatePlan $validatePlan): JsonResponse
    {
        $plan = $this->find($dispatcher, $scope, $plan);

        if ($request->integer('expectedVersion', -1) !== $plan->version) {
            return response()->json(['currentVersion' => $plan->version], 409);
        }

        $data = PlanSaveData::validateAndCreate($request->all());

        try {
            return response()->json($validatePlan->dryRun($plan, $data));
        } catch (PlanStaleException $exception) {
            return response()->json(['currentVersion' => $exception->currentVersion], 409);
        }
    }

    public function publish(string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(PublishPlan::class, $this->find($dispatcher, $scope, $plan));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Plan published — its places are now bookable.')]);

        return back();
    }

    public function unpublish(string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(UnpublishPlan::class, $this->find($dispatcher, $scope, $plan));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Plan unpublished — its places are hidden from the picker.')]);

        return back();
    }

    /**
     * The canonical document as a file (design §6.4): the same bytes
     * `resources:plan-export` writes, so a round trip through the console
     * and the command is byte-stable. A viewer may download it (R14, #385).
     */
    public function export(string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope): StreamedResponse
    {
        /** @var Plan $model */
        $model = $dispatcher->query(PlanForExportQuery::class, $scope->brandIds())->findOrFail($plan);
        $json = $dispatcher->dispatch(ExportPlan::class, $model);

        return response()->streamDownload(
            function () use ($json): void {
                echo $json;
            },
            Str::slug($model->name).'.json',
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * A full document uploaded on the index becomes a new plan (design
     * §6.4). The file is read here and decoded here; what is inside it is
     * `ImportPlan`'s to validate through `SavePlan`, whose validation
     * errors reach the dialog like any other 422.
     */
    public function import(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $this->plans($dispatcher, $scope);

        $validated = $request->validate([
            'brand_id' => ['required', 'ulid', new VisibleBrand],
            'eventId' => ['required', 'ulid'],
            'name' => ['required', 'string', 'max:255'],
            // 2 MB is generous for a document of 2,000 elements (§14 caps
            // v1 there); `mimes` is not used because a JSON body is guessed
            // as text by the sniffer and would be refused for the wrong reason.
            'file' => ['required', 'file', 'max:2048'],
        ]);

        $document = json_decode((string) $validated['file']->get(), true);

        if (! is_array($document)) {
            throw ValidationException::withMessages([
                'file' => __('The file is not a JSON document.'),
            ]);
        }

        // `ImportPlan` replaces the document of an existing plan and takes
        // the model, not a brand id: the row is created first with a 1 m
        // placeholder canvas, and the import then grows the canvas to the
        // document's bounds (`fitCanvas`), exactly as `ImportPlanDocument`
        // does for the token API.
        $plan = $dispatcher->dispatch(
            CreatePlan::class,
            $validated['brand_id'],
            PlanData::validateAndCreate([
                'eventId' => $validated['eventId'],
                'name' => $validated['name'],
                'floorLabel' => null,
                'widthMm' => 1000,
                'heightMm' => 1000,
            ]),
            $request->user()?->getKey(),
        );

        $dispatcher->dispatch(ImportPlan::class, $plan, $document, $request->user()?->getKey(), fitCanvas: true);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Plan imported.')]);

        return to_route('admin.plans.index');
    }

    /**
     * Who holds what, per place (design §8.2 `PlanOccupancyData`), for the
     * editor overlay. Availability is a query over the bookings, never a
     * column on the place (§6.2); the vocabulary matches the picker's
     * `PlaceState` minus `mine`, which has no meaning for an operator.
     */
    public function occupancy(Request $request, string $plan, ActionDispatcher $dispatcher, ConsoleScope $scope, PlanConsoleReader $reader): JsonResponse
    {
        return response()->json($reader->occupancy($this->find($dispatcher, $scope, $plan), $this->mayOpenRegistrations($request)));
    }

    /**
     * An orga reservation on one place (design §7.3): hold plus confirm with
     * holder `operator`. A taken place fails through the exclusion
     * constraint inside the Action and comes back as a field error.
     */
    public function reserve(Request $request, string $plan, string $place, ActionDispatcher $dispatcher, ConsoleScope $scope, PlanConsoleReader $reader): RedirectResponse
    {
        $planModel = $this->find($dispatcher, $scope, $plan);

        // 403 first, as in unreserve: the capability and row rule, asked without an audit
        // row, before the place lookup answers 404 to a viewer who may not reserve at all.
        abort_unless($dispatcher->can(ReservePlaceForOperator::class, $planModel), 403);

        $resource = $reader->place($planModel, $place);

        try {
            $dispatcher->dispatch(ReservePlaceForOperator::class, $resource, (string) $request->user()->getKey());
        } catch (ResourceUnavailableException) {
            throw ValidationException::withMessages([
                'place' => __('Place :ref is already taken.', ['ref' => $resource->ref ?? $resource->label]),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Place :ref reserved.', ['ref' => $resource->ref ?? $resource->label])]);

        return back();
    }

    public function unreserve(string $plan, string $place, ActionDispatcher $dispatcher, ConsoleScope $scope, PlanConsoleReader $reader): RedirectResponse
    {
        $resource = $reader->place($this->find($dispatcher, $scope, $plan), $place);

        // 403 first, as before: the capability and row rule of ReleaseOperatorReservation,
        // asked without an audit row (a `can()`), before the "no reservation" answer.
        abort_unless($dispatcher->can(ReservePlaceForOperator::class, $resource), 403);

        $booking = $reader->operatorReservation($resource);

        if ($booking === null) {
            throw ValidationException::withMessages([
                'place' => __('Place :ref carries no operator reservation.', ['ref' => $resource->ref ?? $resource->label]),
            ]);
        }

        $dispatcher->dispatch(ReleaseOperatorReservation::class, $booking);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Reservation released.')]);

        return back();
    }

    /**
     * The page's Query: the capability check of the console's plans and the
     * builder every finder narrows. Calling it first keeps the old order on
     * the create endpoints — a role without `manage-plans` gets 403 before a
     * validation error — and logs the denial.
     *
     * @return Builder<Plan>
     */
    private function plans(ActionDispatcher $dispatcher, ConsoleScope $scope): Builder
    {
        return $dispatcher->query(PlansAdminQuery::class, $scope->brandIds());
    }

    /**
     * 404 for a plan outside the console scope (#451): every brand of the
     * operator for an operator user, the active brand for a brand user. The
     * console does not confirm that a stranger's plan exists.
     */
    private function find(ActionDispatcher $dispatcher, ConsoleScope $scope, string $plan): Plan
    {
        /** @var Plan */
        return $this->plans($dispatcher, $scope)->findOrFail($plan);
    }

    /** Whether the person may open a registration: decides the occupancy's registration links. */
    private function mayOpenRegistrations(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && Actor::fromPrincipal($user)->can(self::VIEW_REGISTRATIONS);
    }
}
