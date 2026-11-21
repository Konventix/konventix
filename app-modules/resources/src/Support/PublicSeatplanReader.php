<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Resources\Data\CategoryData;
use Konventix\Resources\Data\PlanViewData;
use Konventix\Resources\Data\PublicRowBlockData;
use Konventix\Resources\Data\PublicSeatNameData;
use Konventix\Resources\Data\PublicSeatplanBlockData;
use Konventix\Resources\Data\PublicSeatplanData;
use Konventix\Resources\Data\PublicSeatplanOccupancyData;
use Konventix\Resources\Data\PublicSeatplanResolvedData;
use Konventix\Resources\Enums\ElementKind;
use Konventix\Resources\Enums\PublicPlaceState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\ResourceType;

/**
 * What the public may read about a seat plan (D-RES-07): the plan itself and
 * which of its places are free, occupied or blocked — for a *published* plan
 * of an event that may be *named* on a public page, and nothing else.
 *
 * Both answers are built once and served as JSON text from `BrandCache`
 * (`rememberIn('seating:{event}')`, so 10k viewers are reads of one cached
 * string, not 10k trips through Eloquent): the plan for five minutes — it
 * changes only when somebody saves it, and the scope is bumped then
 * (`Observers\InvalidatePublicSeatplan`, `ProjectEventWindow`) — and the
 * occupancy for the picker's own three seconds, derived from the very map
 * the picker reads (`ComputePlanAvailability::publicStates()`). Each entry
 * carries the body and an ETag of it, so the controller can answer
 * `If-None-Match` without encoding anything. Plain strings, as the cache
 * demands (`.ai/rules/config.md`).
 *
 * The occupancy entry is also where a handle may appear on an occupied place
 * (ADR-0089): only when the event switched names on and the person agreed,
 * built from the same state as the occupancy and under the same TTL, and
 * dropped by a bump of the event's scope when either consent changes
 * (`PublicSeatNames::forgetEventsOf()`, `ProjectEventWindow`). Names are the
 * same for every viewer, which is what lets them sit in a shared string — and
 * so is the label of a booked row (D-RES-17), which rides on the row's block.
 * What differs per viewer, the profile link, is not in it: the seat card asks
 * `PublicSeatProfileLinks` for a signed-in viewer (D-RES-18).
 *
 * The listing check runs when an entry is built, not on every read: a draft,
 * unlisted, archived or foreign event, an unpublished or unknown plan builds
 * `null`, which `BrandCache` never stores — those requests pay two indexed
 * reads each and fill nothing, so a stranger guessing ids cannot grow the
 * cache. Brand scoping is the ambient brand (`BelongsToBrand`): the lean
 * routes resolve it from the host, and another brand's plan is simply not
 * there.
 */
final class PublicSeatplanReader
{
    /** Changes on a save; the scope is bumped then, the TTL is the safety net. */
    public const int PLAN_TTL_SECONDS = 300;

    /** The picker's shared map, no staler. */
    public const int OCCUPANCY_TTL_SECONDS = ComputePlanAvailability::SHARED_TTL_SECONDS;

    public function __construct(
        private readonly ComputePlanAvailability $availability,
        private readonly PublicSeatplanDocument $document,
        private readonly BrandContext $brands,
        private readonly PublicSeatNames $seatNames,
        private readonly PublicRowLabels $rowLabels,
    ) {}

    /**
     * The published plan of a publicly listed event of the current brand, or
     * null. The one rule the block, the editor hint and both endpoints share.
     */
    public function openPlan(string $eventId, string $planId): ?Plan
    {
        $listed = ResourceEventWindow::query()
            ->listedPublicly()
            ->where('event_id', $eventId)
            ->exists();

        if (! $listed) {
            return null;
        }

        return Plan::query()
            ->where('event_id', $eventId)
            ->whereNotNull('published_at')
            ->whereKey($planId)
            ->first();
    }

    /**
     * The props of every published plan of a publicly listed event that has
     * ended, for that event's own page. Empty before it has ended: while the
     * event is ahead its page sells, and the plan is the picker's business.
     *
     * Only the columns the props are built from, because a plan's document can
     * hold 2,000 elements and this runs on every view of the page.
     *
     * @return list<array<string, mixed>>
     */
    public function endedEventPlans(string $eventId): array
    {
        $window = ResourceEventWindow::query()
            ->listedPublicly()
            ->where('event_id', $eventId)
            ->first();

        if ($window === null || ! $window->hasEnded()) {
            return [];
        }

        return $this->publishedPlanProps($eventId);
    }

    /**
     * The props of every published plan of a publicly listed event, ended or
     * not, for the seat plan page a match page links to (#815): during the
     * event, where its players sit. The same block props as the ended event's
     * page, so the page shows exactly what the plan's block shows anywhere.
     *
     * @return list<array<string, mixed>>
     */
    public function listedEventPlans(string $eventId): array
    {
        return $this->hasListedPlans($eventId) ? $this->publishedPlanProps($eventId) : [];
    }

    /**
     * Whether a publicly listed event has a published plan: the match page's
     * link is offered only then. Two existence checks, no document read.
     */
    public function hasListedPlans(string $eventId): bool
    {
        return ResourceEventWindow::query()->listedPublicly()->where('event_id', $eventId)->exists()
            && Plan::query()->where('event_id', $eventId)->whereNotNull('published_at')->exists();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function publishedPlanProps(string $eventId): array
    {
        /** @var list<array<string, mixed>> */
        return Plan::query()
            ->select(['id', 'event_id', 'name', 'floor_label'])
            ->where('event_id', $eventId)
            ->whereNotNull('published_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(static fn (Plan $plan): array => PublicSeatplanResolvedData::ofPlan(
                $plan,
                new PublicSeatplanBlockData(eventId: $eventId, planId: $plan->id),
            )->toArray())
            ->values()
            ->all();
    }

    /**
     * @return array{etag: string, body: string}|null
     */
    public function planBody(string $eventId, string $planId): ?array
    {
        $brand = $this->brands->current();

        if ($brand === null) {
            return null;
        }

        /** @var array{etag: string, body: string}|null */
        return app(BrandCache::class)->rememberIn(
            (string) $brand->getKey(),
            'seating:'.$eventId,
            'public-plan:'.$planId,
            fn (): ?array => $this->buildPlan($eventId, $planId),
            self::PLAN_TTL_SECONDS,
        );
    }

    /**
     * @return array{etag: string, body: string}|null
     */
    public function occupancyBody(string $eventId, string $planId): ?array
    {
        $brand = $this->brands->current();

        if ($brand === null) {
            return null;
        }

        $brandId = (string) $brand->getKey();

        /** @var array{etag: string, body: string}|null */
        return app(BrandCache::class)->rememberIn(
            $brandId,
            'seating:'.$eventId,
            'public-occupancy:'.$planId,
            fn (): ?array => $this->buildOccupancy($brandId, $eventId, $planId),
            self::OCCUPANCY_TTL_SECONDS,
        );
    }

    /**
     * The handle on every occupied place of an open plan, for the event's
     * signed-in attendees (#817, ADR-0089, amendment #817): whatever each occupant chose
     * for the public plan, but still only a confirmed booking, only the
     * occupant the public answer would name and only the handle. Null while
     * the event's switch is off or the plan is not open — the caller, the
     * viewer's own "my seat" answer, decides who is an attendee.
     *
     * Cached beside the occupancy in `seating:{event}`, under the same TTL:
     * every bump that drops a public name (consent, handle, erasure, the
     * switches, a booking) drops this one too.
     *
     * @return array<string, PublicSeatNameData>|null
     */
    public function attendeeNames(string $eventId, string $planId): ?array
    {
        $brand = $this->brands->current();

        if ($brand === null) {
            return null;
        }

        $brandId = (string) $brand->getKey();

        // One indexed read before the cache: most events never switch it on.
        if (! $this->seatNames->enabledForAttendeesOf($brandId, $eventId)) {
            return null;
        }

        /** @var array<string, array{username: string, profileUrl: string|null}>|null $names */
        $names = app(BrandCache::class)->rememberIn(
            $brandId,
            'seating:'.$eventId,
            'attendee-names:'.$planId,
            fn (): ?array => $this->buildAttendeeNames($brandId, $eventId, $planId),
            self::OCCUPANCY_TTL_SECONDS,
        );

        return $names === null ? null : array_map(
            static fn (array $name): PublicSeatNameData => new PublicSeatNameData(username: $name['username'], profileUrl: $name['profileUrl']),
            $names,
        );
    }

    /**
     * @return array<string, array{username: string, profileUrl: string|null}>|null
     */
    private function buildAttendeeNames(string $brandId, string $eventId, string $planId): ?array
    {
        if ($this->openPlan($eventId, $planId) === null) {
            return null;
        }

        $states = $this->availability->publicStates($brandId, $eventId, $planId);
        $rowClaims = $this->availability->publicRowClaims($brandId, $eventId, $planId);
        $names = $this->seatNames->forPlaces($brandId, $this->namablePlaces($states, $rowClaims), everyone: true);
        ksort($names, SORT_STRING);

        return array_map(
            static fn (PublicSeatNameData $name): array => ['username' => $name->username, 'profileUrl' => $name->profileUrl],
            $names,
        );
    }

    /**
     * The places a name may stand on: the occupied ones, and a row ticket's
     * places, whose picked seats carry a handle like any occupied place (an
     * unpicked one never does — `PublicSeatNames` decides).
     *
     * @param  array<string, PublicPlaceState>  $states
     * @param  array<string, list<string>>  $rowClaims  claim id => place ids
     * @return list<string>
     */
    private function namablePlaces(array $states, array $rowClaims): array
    {
        return array_merge(
            array_keys(array_filter(
                $states,
                static fn (PublicPlaceState $state): bool => $state === PublicPlaceState::Occupied,
            )),
            array_merge([], ...array_values($rowClaims)),
        );
    }

    /**
     * @return array{etag: string, body: string}|null
     */
    private function buildPlan(string $eventId, string $planId): ?array
    {
        $plan = $this->openPlan($eventId, $planId);

        if ($plan === null) {
            return null;
        }

        $document = $this->document->of($plan->document);

        $categoryIds = [];

        foreach ($document->elements as $element) {
            if ($element->kind === ElementKind::Place && $element->resourceTypeId !== null) {
                $categoryIds[$element->resourceTypeId] = true;
            }
        }

        $categories = $categoryIds === [] ? [] : array_values(ResourceType::query()
            ->where('event_id', $eventId)
            ->whereIn('id', array_keys($categoryIds))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(static fn (ResourceType $type): CategoryData => new CategoryData(
                id: $type->id,
                name: $type->name,
                token: $type->token,
                symbol: $type->symbol,
                // An organiser's note for registrants, not for the street.
                description: null,
                mode: $type->mode,
            ))
            ->all());

        return $this->entry($this->withoutRows((new PublicSeatplanData(
            eventId: $eventId,
            plan: new PlanViewData(
                id: $plan->id,
                name: $plan->name,
                floorLabel: $plan->floor_label,
                widthMm: $plan->width_mm,
                heightMm: $plan->height_mm,
                // A raster is a media id of the library, not of this page.
                background: null,
                document: $document,
            ),
            categories: $categories,
            ended: ResourceEventWindow::query()->where('event_id', $eventId)->first()?->hasEnded() ?? false,
        ))->toArray()));
    }

    /**
     * Rows are the console's (ADR-0090): `PublicSeatplanDocument` builds the
     * public document without them, and the keys that stand for them in the
     * shared `PlanDocumentData` shape — the document's `seatRows` and each
     * element's `seatRowId` — leave the answer too, so a visitor's JSON does
     * not even say that rows exist.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutRows(array $payload): array
    {
        /** @var array{plan: array{document: array{seatRows?: mixed, elements: list<array<string, mixed>>}}} $payload */
        unset($payload['plan']['document']['seatRows']);

        foreach ($payload['plan']['document']['elements'] as $index => $element) {
            unset($element['seatRowId']);
            $payload['plan']['document']['elements'][$index] = $element;
        }

        return $payload;
    }

    /**
     * @return array{etag: string, body: string}|null
     */
    private function buildOccupancy(string $brandId, string $eventId, string $planId): ?array
    {
        if ($this->openPlan($eventId, $planId) === null) {
            return null;
        }

        $states = $this->availability->publicStates($brandId, $eventId, $planId);
        // By place id, not in whatever order the rows came back: the answer is
        // cached and compared by its body, so its order must not drift.
        ksort($states, SORT_STRING);
        $rowClaims = $this->availability->publicRowClaims($brandId, $eventId, $planId);

        // Names (ADR-0089): the event's switch first — with it off nothing
        // about who sits where is even read, and that includes the group name
        // of a row ticket (ADR-0090, D-RES-14) — and then the people who opted
        // in. They are built in the same entry as the states they belong to.
        $namesEnabled = $this->seatNames->enabledFor($brandId, $eventId);
        $groupNames = $namesEnabled ? $this->seatNames->groupNamesOf($brandId, array_keys($rowClaims)) : [];
        // A booked row's label is public whatever the switch says (D-RES-17):
        // it names a row of the hall, not a person.
        $rowLabels = $this->rowLabels->forClaims($brandId, array_keys($rowClaims));

        // A row ticket's places are blocked; their picked seats may carry a
        // handle like any occupied place (an unpicked one never does).
        $namable = $this->namablePlaces($states, $rowClaims);

        $payload = (new PublicSeatplanOccupancyData(
            eventId: $eventId,
            planId: $planId,
            places: $states,
            namesEnabled: $namesEnabled,
            names: $namesEnabled ? $this->seatNames->forPlaces($brandId, $namable) : [],
            rowBlocks: $this->rowBlocks($rowClaims, $groupNames, $rowLabels),
        ))->toArray();

        // An empty plan is `{}` on the wire, not `[]`: the client reads a map.
        $payload['places'] = (object) $payload['places'];
        $payload['names'] = (object) $payload['names'];

        return $this->entry($payload);
    }

    /**
     * One block per row ticket, in the plan's own order: the places it holds,
     * the label of its row (D-RES-17) and, when the event allows names, its
     * group name. The claim id that keys the inputs never leaves this method.
     *
     * @param  array<string, list<string>>  $rowClaims  claim id => place ids
     * @param  array<string, string>  $groupNames  claim id => group name
     * @param  array<string, string>  $rowLabels  claim id => row label
     * @return list<PublicRowBlockData>
     */
    private function rowBlocks(array $rowClaims, array $groupNames, array $rowLabels): array
    {
        $blocks = [];

        foreach ($rowClaims as $claimId => $placeIds) {
            sort($placeIds);
            $blocks[] = new PublicRowBlockData(
                placeIds: $placeIds,
                groupName: $groupNames[$claimId] ?? null,
                rowLabel: $rowLabels[$claimId] ?? null,
            );
        }

        usort($blocks, static fn (PublicRowBlockData $a, PublicRowBlockData $b): int => strcmp($a->placeIds[0], $b->placeIds[0]));

        return $blocks;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{etag: string, body: string}
     */
    private function entry(array $payload): array
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return ['etag' => md5($body), 'body' => $body];
    }
}
