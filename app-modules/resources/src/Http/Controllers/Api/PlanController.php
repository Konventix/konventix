<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Http\Concerns\ResolvesApiActor;
use Konventix\Resources\Actions\ChangePlanVenue;
use Konventix\Resources\Actions\ExportPlan;
use Konventix\Resources\Actions\ImportPlanDocument;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\ReleaseOperatorReservation;
use Konventix\Resources\Actions\ReservePlaceForOperator;
use Konventix\Resources\Actions\SavePlan;
use Konventix\Resources\Actions\UnpublishPlan;
use Konventix\Resources\Data\ApiPlanData;
use Konventix\Resources\Data\PlaceReservationData;
use Konventix\Resources\Data\PlanConflictData;
use Konventix\Resources\Data\PlanOccupancyData;
use Konventix\Resources\Data\PlanRowData;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Data\PlanSaveResultData;
use Konventix\Resources\Data\PlanVenueData;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Enums\PlanVersionSource;
use Konventix\Resources\Exceptions\PlanConflictException;
use Konventix\Resources\Exceptions\PlanStaleException;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Http\Controllers\Api\Concerns\ResolvesSeatingRows;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Queries\ApiPlanEventWindowQuery;
use Konventix\Resources\Queries\ManagedPlansQuery;
use Konventix\Resources\Queries\PlansAdminQuery;
use Konventix\Resources\Queries\PlansQuery;
use Konventix\Resources\Queries\PlansViewQuery;
use Konventix\Resources\Support\PlanConsoleReader;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A brand's seating plans through the token API: import, publish and export
 * (#277), and since #739 the console's plan list, occupancy, unpublish, venue,
 * whole-plan save and an organiser's place reservations
 * (`Admin\PlanAdminController`, `PlanViewController`) over the same Queries and
 * Actions. The plan is found through the console's finder Query for the
 * capability the console asks (`manage-plans` for the list and the writes,
 * `view-resources` for the occupancy), over the token's brand.
 */
final class PlanController
{
    use ResolvesApiActor;
    use ResolvesSeatingRows;

    #[Endpoint(summary: 'Import a seating plan document as a draft plan', errors: ['validation_failed'], requestShape: ['name' => 'string', 'document' => 'object', 'categoryMap' => 'object'])]
    #[Returns(data: ApiPlanData::class, status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = (string) $request->attributes->get('brand')->getKey();
        abort_unless($dispatcher->query(ApiPlanEventWindowQuery::class, $event)->exists(), 404);

        $name = $request->input('name');
        $document = $request->input('document');
        $categoryMap = $request->input('categoryMap', []);
        $errors = [];

        if (! is_string($name) || $name === '' || mb_strlen($name) > 255) {
            $errors['name'] = 'name is required (at most 255 characters).';
        }

        if (! is_array($document) || $document === []) {
            $errors['document'] = 'document must be a konventix.plan/v1 object.';
        }

        if (! is_array($categoryMap) || collect($categoryMap)->contains(fn ($slug, $source): bool => ! is_string($slug) || $slug === '' || ! is_string($source))) {
            $errors['categoryMap'] = 'categoryMap must map each source category id to a category slug.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $plan = $dispatcher->dispatch(ImportPlanDocument::class, $brandId, $event, $name, $document, $categoryMap);

        return response()->json(['data' => ApiPlanData::ofModel($plan)->toArray()], 201);
    }

    #[Endpoint(summary: 'Publish a plan')]
    #[Returns(data: ApiPlanData::class)]
    public function publish(string $plan, ActionDispatcher $dispatcher): JsonResponse
    {
        $published = $dispatcher->dispatch(PublishPlan::class, $this->find($plan, $dispatcher));

        return response()->json(['data' => ApiPlanData::ofModel($published)->toArray()]);
    }

    #[Endpoint(summary: 'The canonical plan document (konventix.plan/v1 JSON)')]
    public function document(string $plan, ActionDispatcher $dispatcher): Response
    {
        abort_unless(Str::isUlid($plan), 404);
        $model = $dispatcher->query(PlansQuery::class)->whereKey($plan)->firstOrFail();

        return response($dispatcher->dispatch(ExportPlan::class, $model), 200, ['Content-Type' => 'application/json']);
    }

    #[Endpoint(summary: 'List the plans of a brand by name, with event name, place count and version', query: ['eventId' => 'string', 'limit' => '?int'])]
    #[Returns(list: true, data: PlanRowData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, PlanConsoleReader $reader): JsonResponse
    {
        $brandIds = $this->brandIds($request);
        $eventId = $request->query('eventId');

        $page = $dispatcher->query(PlansAdminQuery::class, $brandIds)
            ->when(is_string($eventId) && $eventId !== '', fn ($query) => $query->where('event_id', $eventId))
            ->orderBy('name')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        $figures = $reader->listFigures(collect($page->items()), $brandIds);

        return ListEnvelope::from($page, fn (Plan $plan): array => (new PlanRowData(
            id: (string) $plan->getKey(),
            name: $plan->name,
            eventName: $figures['eventNames'][$plan->event_id] ?? $plan->event_id,
            floorLabel: $plan->floor_label,
            places: (int) ($figures['placeCounts'][$plan->getKey()] ?? 0),
            version: $plan->version,
            publishedAt: $plan->published_at?->toIso8601String(),
        ))->toArray());
    }

    #[Endpoint(summary: 'Who holds what, per place of a plan: state, holder name, row ticket and competition entries')]
    #[Returns(data: PlanOccupancyData::class)]
    public function occupancy(Request $request, string $plan, ActionDispatcher $dispatcher, PlanConsoleReader $reader): JsonResponse
    {
        $model = $this->plan($dispatcher, $request, PlansViewQuery::class, $plan);

        // The console's plan view path: no link into the console (`mayOpenRegistrations` false), the competition overlay on.
        return response()->json(['data' => $reader->occupancy(
            $model,
            mayOpenRegistrations: false,
            withCompetitionEntries: true,
            mayEditGroupNames: $this->apiActor()->can(Permission::BookOnBehalf),
        )->toArray()]);
    }

    #[Endpoint(summary: 'Take a plan off the picker: its places are hidden, existing seats stay')]
    #[Returns(data: ApiPlanData::class)]
    public function unpublish(Request $request, string $plan, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->plan($dispatcher, $request, PlansAdminQuery::class, $plan);

        return response()->json(['data' => ApiPlanData::ofModel($dispatcher->dispatch(UnpublishPlan::class, $model))->toArray()]);
    }

    #[Endpoint(summary: 'Set the venue of a plan, or clear it with null', errors: ['validation_failed'], request: PlanVenueData::class)]
    #[Returns(data: ApiPlanData::class)]
    public function venue(Request $request, string $plan, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->plan($dispatcher, $request, PlansAdminQuery::class, $plan);
        $data = PlanVenueData::validateAndCreate($request->all());

        return response()->json(['data' => ApiPlanData::ofModel($dispatcher->dispatch(ChangePlanVenue::class, $model, $data->venueId))->toArray()]);
    }

    /**
     * The editor's save (design §6.1) on the token API: the stale version is a
     * 409 before anything else is looked at, an occupied place that would be
     * deleted, recategorised or blocked without a `release` resolution (and any
     * booked row) is a 422 on `conflicts` and nothing is written.
     */
    #[Endpoint(
        summary: 'Replace a plan\'s whole layout, checked against its version',
        errors: ['validation_failed', 'http_409'],
        requestShape: ['expectedVersion' => 'int', 'document' => 'object', 'resolutions' => 'object[]'],
    )]
    #[Returns(data: PlanSaveResultData::class)]
    public function save(Request $request, string $plan, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->plan($dispatcher, $request, PlansAdminQuery::class, $plan);

        if ($request->integer('expectedVersion', -1) !== $model->version) {
            throw $this->stale($model->version);
        }

        $data = PlanSaveData::validateAndCreate($request->all());

        try {
            $result = $dispatcher->dispatch(SavePlan::class, $model, $data, $this->actorUserId(), PlanVersionSource::Editor);
        } catch (PlanStaleException $exception) {
            throw $this->stale($exception->currentVersion);
        } catch (PlanConflictException $exception) {
            throw ValidationException::withMessages(['conflicts' => array_map(
                static fn (PlanConflictData $conflict): string => sprintf('%s: %s', $conflict->rowLabel ?? $conflict->ref ?? $conflict->label, $conflict->reason->value),
                $exception->conflicts,
            )]);
        }

        return response()->json(['data' => $result->toArray()]);
    }

    #[Endpoint(summary: 'Reserve one place for the organisers: nobody else can take it', errors: ['validation_failed'])]
    #[Returns(data: PlaceReservationData::class, status: 201)]
    public function reserve(Request $request, string $plan, string $place, ActionDispatcher $dispatcher, PlanConsoleReader $reader): JsonResponse
    {
        $model = $this->plan($dispatcher, $request, PlansAdminQuery::class, $plan);

        // 403 first, as in the console: the capability, asked without an audit row, before the place lookup answers 404.
        abort_unless($dispatcher->can(ReservePlaceForOperator::class, $model), 403);

        $resource = $reader->place($model, $place);

        try {
            $booking = $dispatcher->dispatch(ReservePlaceForOperator::class, $resource, $this->actorUserId());
        } catch (ResourceUnavailableException) {
            throw ValidationException::withMessages([
                'place' => __('Place :ref is already taken.', ['ref' => $resource->ref ?? $resource->label]),
            ]);
        }

        return response()->json(['data' => PlaceReservationData::of($booking, $resource)->toArray()], 201);
    }

    #[Endpoint(summary: 'Release the organisers\' reservation of a place', errors: ['validation_failed'], noContent: true)]
    public function unreserve(Request $request, string $plan, string $place, ActionDispatcher $dispatcher, PlanConsoleReader $reader): Response
    {
        $resource = $reader->place($this->plan($dispatcher, $request, PlansAdminQuery::class, $plan), $place);

        abort_unless($dispatcher->can(ReservePlaceForOperator::class, $resource), 403);

        $booking = $reader->operatorReservation($resource);

        if ($booking === null) {
            throw ValidationException::withMessages([
                'place' => __('Place :ref carries no operator reservation.', ['ref' => $resource->ref ?? $resource->label]),
            ]);
        }

        $dispatcher->dispatch(ReleaseOperatorReservation::class, $booking);

        return response()->noContent();
    }

    private function stale(int $currentVersion): ConflictHttpException
    {
        return new ConflictHttpException(sprintf('The plan is at version %d now: read it again and send expectedVersion %d.', $currentVersion, $currentVersion));
    }

    private function find(string $plan, ActionDispatcher $dispatcher): Plan
    {
        abort_unless(Str::isUlid($plan), 404);

        /** @var Plan */
        return $dispatcher->query(ManagedPlansQuery::class)->findOrFail($plan);
    }
}
