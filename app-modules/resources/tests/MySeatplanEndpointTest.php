<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The signed-in viewer's own seats on a public plan (D-RES-07): fetched by the
 * block after load, so the block stays the same for everyone. Behind `auth`;
 * the answer is the places this person's claim or tickets occupy on that plan
 * — never anybody else's — and the picker they may use.
 *
 * A scene: one listed event, one published plan of four places, a buyer with
 * a claim for two seats, and a friend holding one of the buyer's tickets.
 *
 * @return array{eventId: string, plan: Plan, places: list<Konventix\Resources\Models\Resource>, buyer: User, friend: User, registrationId: string, claim: ResourceClaim, ticket: ResourceAdmission, friendTicket: ResourceAdmission}
 */
function mySeatplanScene(Brand $brand): array
{
    $scene = seatplanBlockScene($brand, places: 4);
    $buyer = User::factory()->create();
    $friend = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($scene['eventId'], $registrationId, (string) $buyer->getKey(), [$scene['type']->id], 2);
    $ticket = seatingAdmission($registrationId, $scene['eventId'], (string) $buyer->getKey(), (string) $buyer->getKey());
    $friendTicket = seatingAdmission($registrationId, $scene['eventId'], (string) $friend->getKey(), (string) $buyer->getKey());

    return [...$scene, 'buyer' => $buyer, 'friend' => $friend, 'registrationId' => $registrationId, 'claim' => $claim, 'ticket' => $ticket, 'friendTicket' => $friendTicket];
}

function mySeatplanUrl(array $scene): string
{
    return '/my/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id;
}

it('is for signed-in viewers only', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = mySeatplanScene($brand);

    $this->getJson(mySeatplanUrl($scene))->assertUnauthorized();
});

it('gives a person with no ticket for the event nothing: no seat, no link', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = mySeatplanScene($brand);
    seatingBooking($scene['places'][0], seatingWindow($scene['eventId'], $brand->getKey()), $scene['registrationId'], $scene['claim']);

    $this->actingAs(User::factory()->create())
        ->getJson(mySeatplanUrl($scene))
        ->assertOk()
        ->assertExactJson(['placeIds' => [], 'pickerUrl' => null, 'rowPlaceIds' => [], 'attendeeNames' => []]);
});

it('gives the buyer the places of the group and the picker of their first ticket', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = mySeatplanScene($brand);
    $window = seatingWindow($scene['eventId'], $brand->getKey());
    [$a, $b, $stranger] = $scene['places'];
    seatingBooking($a, $window, $scene['registrationId'], $scene['claim']);
    seatingBooking($b, $window, $scene['registrationId'], $scene['claim']);
    seatingBooking($stranger, $window, (string) Str::ulid());

    $response = $this->actingAs($scene['buyer'])->getJson(mySeatplanUrl($scene))->assertOk();

    expect($response->json('placeIds'))->toBe(collect([$a->getKey(), $b->getKey()])->sort()->values()->all())
        ->and($response->json('pickerUrl'))->toBe('/my/admissions/'.$scene['ticket']->id.'/seat')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('gives a ticket holder the place bound to their own ticket and nobody else\'s', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = mySeatplanScene($brand);
    $window = seatingWindow($scene['eventId'], $brand->getKey());
    [$buyers, $friends] = $scene['places'];
    seatingBooking($buyers, $window, $scene['registrationId'], $scene['claim'])
        ->forceFill(['admission_id' => $scene['ticket']->id])->save();
    seatingBooking($friends, $window, $scene['registrationId'], $scene['claim'])
        ->forceFill(['admission_id' => $scene['friendTicket']->id])->save();

    $this->actingAs($scene['friend'])
        ->getJson(mySeatplanUrl($scene))
        ->assertOk()
        ->assertExactJson([
            'placeIds' => [$friends->getKey()],
            'pickerUrl' => '/my/admissions/'.$scene['friendTicket']->id.'/seat',
            'rowPlaceIds' => [],
            'attendeeNames' => [],
        ]);
});

it('links a claim the read model has no ticket for to the registration picker', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, places: 2);
    $user = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($scene['eventId'], $registrationId, (string) $user->getKey(), [$scene['type']->id]);
    seatingBooking($scene['places'][1], seatingWindow($scene['eventId'], $brand->getKey()), $registrationId, $claim);

    $this->actingAs($user)
        ->getJson(mySeatplanUrl($scene))
        ->assertOk()
        ->assertExactJson([
            'placeIds' => [$scene['places'][1]->getKey()],
            'pickerUrl' => '/my/registrations/'.$registrationId.'/seat',
            'rowPlaceIds' => [],
            'attendeeNames' => [],
        ]);
});

it('offers the link to a ticket holder who has not chosen yet, without a seat', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = mySeatplanScene($brand);

    $this->actingAs($scene['friend'])
        ->getJson(mySeatplanUrl($scene))
        ->assertOk()
        ->assertExactJson(['placeIds' => [], 'pickerUrl' => '/my/admissions/'.$scene['friendTicket']->id.'/seat', 'rowPlaceIds' => [], 'attendeeNames' => []]);
});

it('ignores released bookings, revoked tickets and released claims, and a seat on another plan', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = mySeatplanScene($brand);
    $window = seatingWindow($scene['eventId'], $brand->getKey());
    seatingBooking($scene['places'][0], $window, $scene['registrationId'], $scene['claim'], BookingState::Released);
    ['places' => $upstairs] = seatingPublishedPlan($scene['eventId'], $scene['type'], 1);
    seatingBooking($upstairs[0], $window, $scene['registrationId'], $scene['claim']);

    $this->actingAs($scene['buyer'])
        ->getJson(mySeatplanUrl($scene))
        ->assertOk()
        ->assertJsonPath('placeIds', []);

    // A revoked ticket and a released claim leave the person with nothing to seat.
    $scene['ticket']->forceFill(['state' => ResourceAdmission::STATE_REVOKED])->save();
    $scene['friendTicket']->forceFill(['state' => ResourceAdmission::STATE_REVOKED])->save();
    $scene['claim']->forceFill(['state' => ClaimState::Released])->save();

    $this->actingAs($scene['buyer'])
        ->getJson(mySeatplanUrl($scene))
        ->assertOk()
        ->assertExactJson(['placeIds' => [], 'pickerUrl' => null, 'rowPlaceIds' => [], 'attendeeNames' => []]);
});

it('answers 404 for an unpublished or unknown plan, another brand\'s plan and a module that is off', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = mySeatplanScene($brand);
    $draft = seatplanBlockScene($brand, published: false);
    $viewer = $this->actingAs($scene['buyer']);

    $viewer->getJson(mySeatplanUrl($draft))->assertNotFound();
    $viewer->getJson('/my/seatplans/'.$scene['eventId'].'/'.Str::ulid())->assertNotFound();
    $viewer->getJson('/my/seatplans/'.Str::ulid().'/'.$scene['plan']->id)->assertNotFound();

    $other = Brand::factory()->withDomain('other-brand.test')->create();
    $this->activateModule('resources', $other);

    $viewer->getJson('http://other-brand.test'.mySeatplanUrl($scene))->assertNotFound();
});
