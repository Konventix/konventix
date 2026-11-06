<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Konventix\Event\Events\EventArchived;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\UnpublishPlan;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanElementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Support\ComputePlanAvailability;

/**
 * The two public, stateless answers behind the `public-seatplan` block
 * (D-RES-07): the plan's public subset and its occupancy without occupant
 * identity, for anybody on the brand's host — no session, no cookie — cached
 * as one JSON string each in `seating:{event}` and invalidated when the plan,
 * a category or the event's listing changes.
 *
 * `seatplanBlockScene()` lives in PublicSeatplanBlockTest.php, which every
 * run of this module loads; the endpoint helpers below are this file's own.
 */
beforeEach(function (): void {
    Cache::store((string) config('cache.brand_store'))->flush();
});

function seatplanPlanUrl(array $scene): string
{
    return '/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id;
}

/**
 * The tables a warm request must not read.
 *
 * @return list<string>
 */
function seatplanReadTables(): array
{
    return ['resource_plans', 'resources', 'resource_bookings', 'resource_types', 'resource_event_windows'];
}

/**
 * @param  list<string>  $queries
 * @return list<string>
 */
function seatplanQueriesOnPlanTables(array $queries): array
{
    return array_values(array_filter($queries, function (string $sql): bool {
        foreach (seatplanReadTables() as $table) {
            if (preg_match('/from "'.$table.'"|join "'.$table.'"/', $sql) === 1) {
                return true;
            }
        }

        return false;
    }));
}

it('serves the plan\'s public subset: the hall, its places and the categories they use, nothing else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);
    $unused = seatingCategory($scene['eventId'], slug: 'vip', token: 'accent');
    $unused->forceFill(['description' => 'Reserved for sponsors'])->save();
    $scene['type']->forceFill(['description' => 'Internal note'])->save();

    $response = $this->getJson(seatplanPlanUrl($scene))->assertOk();
    $payload = $response->json();

    expect(array_keys($payload))->toBe(['eventId', 'plan', 'categories', 'ended'])
        ->and($payload['eventId'])->toBe($scene['eventId'])
        ->and($payload['plan']['id'])->toBe($scene['plan']->id)
        ->and($payload['plan']['name'])->toBe($scene['plan']->name)
        ->and($payload['plan']['widthMm'])->toBe(10000)
        ->and($payload['plan']['background'])->toBeNull()
        ->and(collect($payload['plan']['document']['elements'])->pluck('kind')->unique()->sort()->values()->all())->toBe(['group', 'place', 'zone'])
        ->and(collect($payload['plan']['document']['elements'])->where('kind', 'place'))->toHaveCount(3)
        // Only the categories the plan's places use, without the organiser's note.
        ->and($payload['categories'])->toHaveCount(1)
        ->and($payload['categories'][0]['id'])->toBe($scene['type']->id)
        ->and($payload['categories'][0]['name'])->toBe('Seat')
        ->and($payload['categories'][0]['token'])->toBe('chart-1')
        ->and($payload['categories'][0]['description'])->toBeNull();
});

it('keeps the editor\'s bookkeeping and inactive stations out of the public document', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);

    $extra = [
        seatingStation('Infopoint', ['stationType' => 'infopoint', 'active' => true]),
        seatingStation('Closed desk', ['stationType' => 'checkin', 'active' => false]),
        seatingRawElement('annotation', ['text' => 'Emergency exit', 'fontSizeMm' => 300, 'locked' => true, 'originId' => (string) Str::ulid(), 'layer' => 'staff']),
        seatingRawElement('fixture', ['fixtureType' => 'stage', 'label' => 'Stage', 'detached' => true]),
    ];
    $document = $scene['plan']->document;
    $scene['plan']->forceFill(['document' => new PlanDocumentData(
        schema: $document->schema,
        elements: [...$document->elements, ...array_map(fn (array $raw): PlanElementData => PlanElementData::from($raw), $extra)],
    )])->save();

    $elements = collect($this->getJson(seatplanPlanUrl($scene))->assertOk()->json('plan.document.elements'));

    expect($elements->where('kind', 'station')->pluck('label')->all())->toBe(['Infopoint'])
        ->and($elements->where('kind', 'station')->first()['stationType'])->toBe('infopoint')
        ->and($elements->where('kind', 'annotation')->first()['text'])->toBe('Emergency exit')
        ->and($elements->where('kind', 'fixture')->first()['fixtureType'])->toBe('stage');

    foreach ($elements as $element) {
        expect($element['locked'])->toBeFalse()
            ->and($element['originId'])->toBeNull()
            ->and($element['detached'])->toBeFalse()
            ->and($element['layer'])->toBe('default')
            ->and($element['layout'])->toBeNull()
            ->and($element['labelSchema'])->toBeNull();
    }
});

it('says nothing of rows: no seatRows in the document and no seatRowId on an element', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);

    // The organiser forms a row of the plan's places and saves: the console
    // has it, a visitor's answer does not even have the keys (ADR-0090).
    $row = seatingRawRow('Reihe VIP', groupsOnly: true);
    $document = $scene['plan']->document;
    $elements = array_map(
        fn (PlanElementData $element): array => $element->kind->value === 'place' ? [...$element->toArray(), 'seatRowId' => $row['id']] : $element->toArray(),
        $document->elements,
    );
    seatingSave($scene['plan'], PlanDocumentData::from(['schema' => $document->schema, 'elements' => $elements, 'seatRows' => [$row]]));
    $scene['plan']->refresh();
    expect($scene['plan']->document->seatRows)->toHaveCount(1);

    Cache::store((string) config('cache.brand_store'))->flush();
    $response = $this->getJson(seatplanPlanUrl($scene))->assertOk();
    $payload = $response->json();

    expect($payload['plan']['document'])->not->toHaveKey('seatRows')
        ->and(collect($payload['plan']['document']['elements'])->every(fn (array $element): bool => ! array_key_exists('seatRowId', $element)))->toBeTrue()
        ->and($response->getContent())->not->toContain('Reihe VIP')->not->toContain($row['id']);
});

it('reports every place as free, occupied or blocked, and never says by whom', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 4);
    [$free, $held, $booked, $blocked] = $scene['places'];
    $blocked->forceFill(['blocked' => true])->save();
    $window = seatingWindow($scene['eventId'], $brand->getKey());
    $heldBy = (string) Str::ulid();
    $bookedBy = (string) Str::ulid();
    $claim = seatingClaim($scene['eventId'], $bookedBy, (string) Str::ulid(), [$scene['type']->id]);
    seatingBooking($held, $window, $heldBy, state: BookingState::Held);
    seatingBooking($booked, $window, $bookedBy, $claim);

    $response = $this->getJson(seatplanPlanUrl($scene).'/occupancy')->assertOk();

    expect($response->json())->toBe([
        'eventId' => $scene['eventId'],
        'planId' => $scene['plan']->id,
        'places' => [
            $free->getKey() => 'free',
            $held->getKey() => 'occupied',
            $booked->getKey() => 'occupied',
            $blocked->getKey() => 'blocked',
        ],
        // ADR-0089: names are off until the event and the person both say so.
        'namesEnabled' => false,
        'names' => [],
        // ADR-0090: no row ticket holds a place of this plan.
        'rowBlocks' => [],
    ]);

    // No registration, claim or user id anywhere in the body.
    foreach ([$heldBy, $bookedBy, $claim->getKey(), (string) $claim->registrant_user_id] as $identity) {
        expect($response->getContent())->not->toContain($identity);
    }
});

it('answers only for the plan asked about, even when the event has two', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    ['plan' => $upstairs, 'places' => $upstairsPlaces] = seatingPublishedPlan($scene['eventId'], $scene['type'], 3);
    seatingBooking($upstairsPlaces[0], seatingWindow($scene['eventId'], $brand->getKey()), (string) Str::ulid());

    $ground = $this->getJson(seatplanPlanUrl($scene).'/occupancy')->assertOk()->json('places');
    $upper = $this->getJson('/seatplans/'.$scene['eventId'].'/'.$upstairs->id.'/occupancy')->assertOk()->json('places');

    expect($ground)->toHaveCount(2)
        ->and($ground)->not->toHaveKey($upstairsPlaces[0]->getKey())
        ->and($upper)->toHaveCount(3)
        ->and($upper[$upstairsPlaces[0]->getKey()])->toBe('occupied');
});

it('is public and stateless: cacheable by anybody, with an ETag, and it sets no cookie', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand);

    $plan = $this->getJson(seatplanPlanUrl($scene))->assertOk();
    $occupancy = $this->getJson(seatplanPlanUrl($scene).'/occupancy')->assertOk();

    foreach ([$plan, $occupancy] as $response) {
        expect($response->headers->get('Content-Type'))->toContain('application/json')
            ->and($response->headers->get('Cache-Control'))->toContain('public')
            ->and($response->headers->get('Cache-Control'))->not->toContain('no-store')
            ->and($response->headers->get('Cache-Control'))->not->toContain('private')
            ->and($response->headers->get('ETag'))->toMatch('/^"[0-9a-f]{32}"$/')
            ->and($response->headers->getCookies())->toBe([]);
    }

    expect($plan->headers->get('Cache-Control'))->toContain('max-age=120')
        ->and($occupancy->headers->get('Cache-Control'))->toContain('max-age=10');
});

it('answers a repeat visit\'s If-None-Match with 304 and no body until the answer changes', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);

    foreach (['', '/occupancy'] as $suffix) {
        $url = seatplanPlanUrl($scene).$suffix;
        $etag = $this->getJson($url)->assertOk()->headers->get('ETag');

        $this->getJson($url, ['If-None-Match' => $etag])->assertStatus(304)->assertNoContent(304);
    }

    // A booking changes the occupancy, so its old ETag no longer matches.
    $url = seatplanPlanUrl($scene).'/occupancy';
    $etag = $this->getJson($url)->headers->get('ETag');
    seatingBooking($scene['places'][0], seatingWindow($scene['eventId'], $brand->getKey()), (string) Str::ulid());
    $this->travel(4)->seconds();

    $changed = $this->getJson($url, ['If-None-Match' => $etag])->assertOk();

    expect($changed->headers->get('ETag'))->not->toBe($etag);
});

it('answers 404 for everything the public may not see, the same for all of it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $draft = seatplanBlockScene($brand, listed: false);
    $unlisted = seatplanBlockScene($brand, listed: false);
    seatingListPublicly($unlisted['eventId'], $brand->getKey(), visibility: 'unlisted');
    $unpublished = seatplanBlockScene($brand, published: false);
    $listed = seatplanBlockScene($brand);

    $urls = [
        'draft event' => seatplanPlanUrl($draft),
        'unlisted event' => seatplanPlanUrl($unlisted),
        'unpublished plan' => seatplanPlanUrl($unpublished),
        'unknown plan' => '/seatplans/'.$listed['eventId'].'/'.Str::ulid(),
        'unknown event' => '/seatplans/'.Str::ulid().'/'.$listed['plan']->id,
        'plan of another event' => '/seatplans/'.$draft['eventId'].'/'.$listed['plan']->id,
    ];

    foreach ($urls as $case => $url) {
        $this->getJson($url)->assertNotFound();
        $this->getJson($url.'/occupancy')->assertNotFound();
    }

    $this->getJson('/seatplans/not-an-id/also-not')->assertNotFound();
});

it('answers 404 for another brand\'s plan and for a brand whose module is off', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand);

    $this->getJson(seatplanPlanUrl($scene))->assertOk();

    $other = Brand::factory()->withDomain('other-brand.test')->create();
    $this->activateModule('resources', $other);

    $this->getJson('http://other-brand.test'.seatplanPlanUrl($scene))->assertNotFound();
    $this->getJson('http://other-brand.test'.seatplanPlanUrl($scene).'/occupancy')->assertNotFound();

    $off = Brand::factory()->withDomain('off-brand.test')->create();
    app(BrandContext::class)->set($off);
    $offScene = seatplanBlockScene($off);

    $this->getJson('http://off-brand.test'.seatplanPlanUrl($offScene))->assertNotFound();
});

it('reads no plan table when the answers are warm', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);
    $url = seatplanPlanUrl($scene);

    $this->getJson($url)->assertOk();
    $this->getJson($url.'/occupancy')->assertOk();

    $warmPlan = queryBudgetQueries(fn () => $this->getJson($url)->assertOk());
    $warmOccupancy = queryBudgetQueries(fn () => $this->getJson($url.'/occupancy')->assertOk());

    expect(seatplanQueriesOnPlanTables($warmPlan))->toBe([])
        ->and(seatplanQueriesOnPlanTables($warmOccupancy))->toBe([]);
});

it('builds the occupancy from the picker\'s shared map instead of reading the bookings again', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 3);
    $claim = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$scene['type']->id]);

    // The picker warms the map...
    app(ComputePlanAvailability::class)->handle($claim);

    // ...and the public occupancy, built cold, only checks the gate.
    $queries = queryBudgetQueries(fn () => $this->getJson(seatplanPlanUrl($scene).'/occupancy')->assertOk());

    expect(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, '"resource_bookings"') || str_contains($sql, 'from "resources"'))->all())->toBe([]);
});

it('shows a booking within the picker\'s three seconds, not before', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    $url = seatplanPlanUrl($scene).'/occupancy';
    $place = $scene['places'][0];

    expect($this->getJson($url)->json('places.'.$place->getKey()))->toBe('free');

    seatingBooking($place, seatingWindow($scene['eventId'], $brand->getKey()), (string) Str::ulid());

    expect($this->getJson($url)->json('places.'.$place->getKey()))->toBe('free');

    $this->travel(4)->seconds();

    expect($this->getJson($url)->json('places.'.$place->getKey()))->toBe('occupied');
});

it('drops the cached plan the moment it is saved, renamed, withdrawn or its event is archived', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    $url = seatplanPlanUrl($scene);

    expect($this->getJson($url)->json('plan.name'))->toBe($scene['plan']->name)
        ->and($this->getJson($url)->json('categories.0.name'))->toBe('Seat');

    // A plan saved (any model save, as SavePlan ends in one).
    $scene['plan']->forceFill(['name' => 'Renamed hall'])->save();
    expect($this->getJson($url)->json('plan.name'))->toBe('Renamed hall');

    // A category renamed.
    $scene['type']->forceFill(['name' => 'Premium seat'])->save();
    expect($this->getJson($url)->json('categories.0.name'))->toBe('Premium seat');

    // The plan withdrawn: the very next request is a 404, not a cached answer.
    app(ActionDispatcher::class)
        ->as(Actor::system('resources:test-withdraw'))
        ->dispatch(UnpublishPlan::class, Plan::query()->findOrFail($scene['plan']->id));
    $this->getJson($url)->assertNotFound();
    $this->getJson($url.'/occupancy')->assertNotFound();

    // Published again, then its event archived.
    app(ActionDispatcher::class)
        ->as(Actor::system('resources:test-withdraw'))
        ->dispatch(PublishPlan::class, Plan::query()->findOrFail($scene['plan']->id));
    $this->getJson($url)->assertOk();
    event(new EventArchived(eventId: $scene['eventId'], brandId: $brand->getKey(), archivedAt: now()->toIso8601String()));
    $this->getJson($url)->assertNotFound();
});

it('keeps answering past the three seconds, while one request refills the occupancy', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    $url = seatplanPlanUrl($scene).'/occupancy';

    $this->getJson($url)->assertOk();
    $this->travel(4)->seconds();

    // Past the three seconds but inside the grace: still an answer, never a 5xx or a 404.
    $this->getJson($url)->assertOk()->assertJsonPath('planId', $scene['plan']->id);
});

it('survives a category deleted under a plan', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 1);
    ResourceType::query()->whereKey($scene['type']->id)->delete();

    $payload = $this->getJson(seatplanPlanUrl($scene))->assertOk()->json();

    expect($payload['categories'])->toBe([])
        ->and(collect($payload['plan']['document']['elements'])->where('kind', 'place'))->toHaveCount(1);
});
