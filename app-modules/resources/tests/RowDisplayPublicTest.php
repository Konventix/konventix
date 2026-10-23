<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\SetRowGroupName;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\PlaceState;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\ComputePlanAvailability;

/**
 * How a booked row reads on the public seat plan (ADR-0090, D-RES-14, #615):
 * blocked everywhere, "blocked by row ticket" with the buyer's group name only
 * while the event's seat-names switch is on, and the handle of a picked seat's
 * holder on top of the existing opt-in — never anybody on an unpicked seat, and
 * never a real name, a claim, a registration or a user id.
 *
 * Helpers prefixed `rowDisplay` (process-global, `.ai/rules/tests.md`).
 */
beforeEach(function (): void {
    Cache::store((string) config('cache.brand_store'))->flush();
});

it('reads every place a row ticket holds as blocked, held or confirmed, and says which blocked places are one ticket\'s', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 3);
    rowDisplayTake($scene, state: BookingState::Held);

    $answer = rowDisplayOccupancy($this, $scene);
    $ids = rowDisplayIds($scene);
    sort($ids);

    expect(array_unique(array_values($answer['places'])))->toBe(['blocked'])
        ->and($answer['rowBlocks'])->toBe([['placeIds' => $ids, 'groupName' => null, 'rowLabel' => 'Reihe 3']]);
});

it('keeps singles occupied and an ordinary block blocked, and a row ticket\'s block apart from both', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2);
    $other = seatplanBlockScene($brand, places: 1);
    // Row ticket on the first scene, a single's booking and a blocked place on a plan of the same brand's other event.
    rowDisplayTake($scene);
    $single = seatingClaim($other['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$other['type']->id]);
    seatingBooking($other['places'][0], seatingWindow($other['eventId'], $brand->getKey()), (string) $single->registration_id, $single);

    $one = rowDisplayOccupancy($this, $scene);
    $two = rowDisplayOccupancy($this, $other);

    expect($one['rowBlocks'])->toHaveCount(1)
        ->and($two['rowBlocks'])->toBe([])
        ->and($two['places'][$other['places'][0]->getKey()])->toBe('occupied');
});

it('keeps the group name out of the answer, and never reads it, while the event\'s switch is off', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 3);
    $buyer = rowDisplayPerson('captain', 'Carla Kapitän');
    $take = rowDisplayTake($scene, groupName: 'Clan Alpha', registrantId: (string) $buyer->getKey());
    rowDisplayPick($take, 0, (string) $buyer->getKey());

    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $this->getJson('/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/occupancy')->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    DB::disableQueryLog();

    $answer = $response->json();

    expect($answer['namesEnabled'])->toBeFalse()
        ->and($answer['names'])->toBe([])
        ->and($answer['rowBlocks'][0]['groupName'])->toBeNull()
        ->and($response->getContent())->not->toContain('Clan Alpha')
        ->and($queries)->not->toContain('group_name');
});

it('prints the group name and the handle of a picked seat when the event\'s switch is on and the holder agreed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 4);
    rowDisplayNames($scene, $brand, true);
    $buyer = rowDisplayPerson('captain', 'Carla Kapitän');
    $mate = rowDisplayPerson('mate', 'Max Mitspieler');
    $shy = rowDisplayPerson('shy', 'Sven Scheu', shares: false);
    $take = rowDisplayTake($scene, groupName: 'Clan Alpha', registrantId: (string) $buyer->getKey());
    rowDisplayPick($take, 0, (string) $mate->getKey());
    rowDisplayPick($take, 1, (string) $shy->getKey());

    $response = $this->getJson('/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/occupancy')->assertOk();
    $answer = $response->json();

    expect($answer['namesEnabled'])->toBeTrue()
        ->and($answer['rowBlocks'][0]['groupName'])->toBe('Clan Alpha')
        // The mate's picked seat carries the handle; the shy holder's does not, and nobody is on the unpicked two.
        ->and($answer['names'])->toBe([$scene['places'][0]->getKey() => ['username' => 'mate', 'profileUrl' => null]])
        ->and(array_unique(array_values($answer['places'])))->toBe(['blocked']);

    // A handle is all a stranger learns of anybody: no real name, e-mail or id.
    foreach (['Carla', 'Kapitän', 'Max Mitspieler', 'Sven', 'private-mail.example', (string) $buyer->getKey(), (string) $mate->getKey(), $take['claim']->id, $take['registrationId']] as $secret) {
        expect($response->getContent())->not->toContain($secret);
    }
});

it('names nobody on an unpicked seat of a row, not even a buyer who opted in', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 3);
    rowDisplayNames($scene, $brand, true);
    $buyer = rowDisplayPerson('captain');
    // Nothing picked: three confirmed places of the claim, none bound to a ticket.
    rowDisplayTake($scene, groupName: 'Clan Alpha', registrantId: (string) $buyer->getKey());

    $answer = rowDisplayOccupancy($this, $scene);

    expect($answer['names'])->toBe([])
        ->and($answer['rowBlocks'][0]['groupName'])->toBe('Clan Alpha');
});

it('names nobody on a seat bound to a ticket nobody holds, rather than falling back to the buyer', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2);
    rowDisplayNames($scene, $brand, true);
    $buyer = rowDisplayPerson('captain');
    $take = rowDisplayTake($scene, registrantId: (string) $buyer->getKey());
    rowDisplayPick($take, 0, null);

    expect(rowDisplayOccupancy($this, $scene)['names'])->toBe([]);
});

it('keeps the group name out until the places are confirmed: a hold is provisional', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2);
    rowDisplayNames($scene, $brand, true);
    $take = rowDisplayTake($scene, groupName: 'Clan Alpha', state: BookingState::Held);

    $held = rowDisplayOccupancy($this, $scene);

    expect($held['rowBlocks'][0])->toBe(['placeIds' => rowDisplayIds($scene), 'groupName' => null, 'rowLabel' => 'Reihe 3']);

    foreach ($take['bookings'] as $booking) {
        $booking->forceFill(['state' => BookingState::Confirmed])->save();
    }

    app(BrandCache::class)->bumpScope($brand->getKey(), 'seating:'.$scene['eventId']);

    expect(rowDisplayOccupancy($this, $scene)['rowBlocks'][0]['groupName'])->toBe('Clan Alpha');
});

it('never prints the claim, the registration or the row itself, with names on or off; the row\'s label only as the block\'s own field (D-RES-17)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 3, label: 'Reihe 3');
    $take = rowDisplayTake($scene, groupName: 'Clan Alpha');

    foreach ([false, true] as $on) {
        rowDisplayNames($scene, $brand, $on);
        $body = $this->getJson('/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/occupancy')->assertOk()->getContent();
        $planBody = $this->getJson('/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id)->assertOk()->getContent();

        foreach ([$body, $planBody] as $text) {
            foreach ([$take['claim']->id, $take['registrationId'], $take['registrantId'], $scene['row']->id, 'seatRow'] as $secret) {
                expect($text)->not->toContain($secret);
            }
        }

        // The label is the one thing of the row that is public, and only on a booked row's block.
        expect($body)->toContain('"rowLabel":"Reihe 3"')
            ->and($planBody)->not->toContain('Reihe 3');
    }
});

it('shows a new group name at the next read: setting it drops the cached answer', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2);
    rowDisplayNames($scene, $brand, true);
    $take = rowDisplayTake($scene, groupName: 'Clan Alpha');

    expect(rowDisplayOccupancy($this, $scene)['rowBlocks'][0]['groupName'])->toBe('Clan Alpha');

    app(SetRowGroupName::class)->handle($take['claim'], 'Team Bravo', SetRowGroupName::ACTOR_REGISTRANT, $take['registrantId']);

    expect(rowDisplayOccupancy($this, $scene)['rowBlocks'][0]['groupName'])->toBe('Team Bravo');

    app(SetRowGroupName::class)->handle($take['claim'], '', SetRowGroupName::ACTOR_REGISTRANT, $take['registrantId']);

    expect(rowDisplayOccupancy($this, $scene)['rowBlocks'][0]['groupName'])->toBeNull();
});

it('counts a row ticket\'s places as not available, never as taken, in the shared map', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2);
    rowDisplayTake($scene);

    $states = app(ComputePlanAvailability::class)->publicStates($brand->getKey(), $scene['eventId'], $scene['plan']->id);
    $claims = app(ComputePlanAvailability::class)->publicRowClaims($brand->getKey(), $scene['eventId'], $scene['plan']->id);

    expect(collect($states)->map(fn ($state) => $state->value)->unique()->values()->all())->toBe(['blocked'])
        ->and($claims)->toHaveCount(1)
        ->and(array_values($claims)[0])->toHaveCount(2);
});

it('tells a single ticket that a row ticket holds the place and that an empty groups-only row is for groups', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $booked = rowDisplayScene($brand, places: 2, label: 'Reihe 1');
    rowDisplayTake($booked);
    $reserved = rowDisplayScene($brand, places: 2, label: 'Reihe 2', groupsOnly: true);
    $single = seatingClaim($booked['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$booked['type']->id]);
    $singleElsewhere = seatingClaim($reserved['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$reserved['type']->id]);
    $rowClaim = ResourceClaim::factory()
        ->forEvent($reserved['eventId'])
        ->forResourceTypes($reserved['type']->id)
        ->forRow($reserved['row']->id, 2, 10)
        ->create(['state' => ClaimState::Unplaced]);

    $viewsBooked = app(ComputePlanAvailability::class)->handle($single)->places;
    $viewsReserved = app(ComputePlanAvailability::class)->handle($singleElsewhere)->places;
    $viewsByRowTicket = app(ComputePlanAvailability::class)->handle($rowClaim)->places;

    foreach ($booked['places'] as $place) {
        expect($viewsBooked[$place->getKey()])->toBe(PlaceState::RowReserved);
    }

    foreach ($reserved['places'] as $place) {
        expect($viewsReserved[$place->getKey()])->toBe(PlaceState::GroupsReserved)
            // A row ticket may take a groups-only row, so it is never "reserved
            // for groups" to one; a row ticket's picker reads only its own row
            // (#613, design §7.1) — this claim holds none, so nothing is
            // pickable, and choosing another row is the row switch's.
            ->and($viewsByRowTicket[$place->getKey()])->toBe(PlaceState::Unavailable);
    }
});

it('keeps a seat a single already holds in a row that became groups-only taken, not reserved', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayScene($brand, places: 2, groupsOnly: true);
    $seated = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$scene['type']->id]);
    seatingBooking($scene['places'][0], $scene['window'], (string) $seated->registration_id, $seated);
    $other = seatingClaim($scene['eventId'], (string) Str::ulid(), (string) Str::ulid(), [$scene['type']->id]);

    $states = app(ComputePlanAvailability::class)->handle($other)->places;

    expect($states[$scene['places'][0]->getKey()])->toBe(PlaceState::Booked)
        ->and($states[$scene['places'][1]->getKey()])->toBe(PlaceState::GroupsReserved);
});

/**
 * A plan of four places in two rows, "Reihe 3" and "Reihe 9"; only the first is
 * booked by a row ticket. Returns the scene narrowed to the booked row's places.
 *
 * @return array<string, mixed>
 */
function rowDisplayTwoRows(Brand $brand): array
{
    $scene = rowDisplayScene($brand, places: 4, label: 'Reihe 3');
    $other = SeatRow::factory()->forPlan($scene['plan'])->create(['label' => 'Reihe 9', 'seat_count' => 2]);

    foreach (array_slice($scene['places'], 2) as $index => $place) {
        $place->forceFill(['seat_row_id' => $other->id, 'seat_row_position' => $index + 1])->save();
    }

    return [...$scene, 'places' => array_slice($scene['places'], 0, 2), 'unbooked' => array_slice($scene['places'], 2)];
}

it('prints a booked row\'s label whatever the event\'s switch says, and never the label of a row nobody booked (D-RES-17)', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayTwoRows($brand);
    rowDisplayTake($scene, groupName: 'Clan Alpha');

    $off = $this->getJson('/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/occupancy')->assertOk();

    expect($off->json('namesEnabled'))->toBeFalse()
        // The switch is off: the group name is not even read, the row's label is public.
        ->and($off->json('rowBlocks'))->toBe([['placeIds' => rowDisplayIds($scene), 'groupName' => null, 'rowLabel' => 'Reihe 3']])
        ->and($off->getContent())->not->toContain('Reihe 9');

    foreach ($scene['unbooked'] as $place) {
        expect($off->json('places')[$place->getKey()])->toBe('free');
    }

    rowDisplayNames($scene, $brand, true);

    expect(rowDisplayOccupancy($this, $scene)['rowBlocks'])->toBe([['placeIds' => rowDisplayIds($scene), 'groupName' => 'Clan Alpha', 'rowLabel' => 'Reihe 3']]);
});

it('keeps the rows themselves out of the plan answer: a label rides on the occupancy\'s block and nowhere else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayTwoRows($brand);
    rowDisplayTake($scene);

    $plan = $this->getJson('/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id)->assertOk();
    $document = $plan->json('plan.document');

    expect($document)->not->toHaveKey('seatRows')
        ->and(collect($document['elements'])->every(fn (array $element): bool => ! array_key_exists('seatRowId', $element)))->toBeTrue()
        ->and($plan->getContent())->not->toContain('Reihe 3')->not->toContain('Reihe 9')->not->toContain($scene['row']->id);
});

it('reads the labels of any number of booked rows in one query, not one per block', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = rowDisplayTwoRows($brand);
    $reads = function () use ($scene): int {
        app(BrandCache::class)->bumpScope($scene['window']->brand_id, 'seating:'.$scene['eventId']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id.'/occupancy')->assertOk();
        $count = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, '"resource_seat_rows"'))->count();
        DB::disableQueryLog();

        return $count;
    };

    rowDisplayTake($scene);
    $oneBlock = $reads();

    // The second row booked by a second row ticket of the same plan.
    rowDisplayTake([...$scene, 'row' => SeatRow::query()->where('label', 'Reihe 9')->sole(), 'places' => $scene['unbooked']]);
    $twoBlocks = $reads();

    expect(collect(rowDisplayOccupancy($this, $scene)['rowBlocks'])->pluck('rowLabel')->all())->toBe(['Reihe 3', 'Reihe 9'])
        ->and($oneBlock)->toBeGreaterThan(0)
        ->and($twoBlocks)->toBe($oneBlock);
});
