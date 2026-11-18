<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Actions\GrantCrewSeat;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\PublicOffers;
use Konventix\Registration\Stats\EventRegistrationStats;
use Konventix\Registration\Stats\PublicTicketStats;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\CapacityMode;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;
use Konventix\Staffing\Actions\AddCrewMember;
use Konventix\Staffing\Actions\RemoveCrewMember;
use Konventix\Staffing\Actions\SetCrewSeat;
use Konventix\Staffing\Events\CrewSeatGranted;
use Konventix\Staffing\Events\CrewSeatRevoked;
use Konventix\Staffing\Exceptions\SeatCategoryGone;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/*
 * A seat for a crew member (#803): Staffing keeps the category on the crew list
 * row and announces it; Registration keeps a free, system-managed registration
 * with the seating grant; Resources makes the claim, and the person picks the
 * place in the ordinary picker. Helpers prefixed `crewSeat*` (process-global).
 */

/**
 * A world of one event with a published plan: the category "orga" with `$places`
 * places, and "lounge" with two, a crew member on the list, the module on.
 *
 * @return array{summary: EventSummary, brand: Brand, userId: string, member: CrewMember, orga: ResourceType, lounge: ResourceType, plan: array{plan: Plan, places: list<Konventix\Resources\Models\Resource>}}
 */
function crewSeatWorld(int $places = 2): array
{
    $brand = test()->withBrand();
    test()->activateModule('resources');
    $summary = staffingSummary();
    seatingWindow($summary->event_id, $brand->id);

    $orga = ResourceType::factory()->forEvent($summary->event_id)->create(['name' => 'orga', 'slug' => 'orga']);
    $lounge = ResourceType::factory()->forEvent($summary->event_id)->create(['name' => 'lounge', 'slug' => 'lounge']);
    $plan = seatingPublishedPlan($summary->event_id, $orga, $places);

    $userId = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $userId, 'display_name' => 'Ada', 'username' => 'ada'.Str::lower(Str::random(3)), 'email' => 'ada@x.test']);
    StafferMembership::query()->create(['user_id' => $userId]);
    $member = app(AddCrewMember::class)->handle($summary, $userId, null);

    return ['summary' => $summary, 'brand' => $brand, 'userId' => $userId, 'member' => $member, 'orga' => $orga, 'lounge' => $lounge, 'plan' => $plan];
}

/** @return list<Registration> */
function crewSeatRegistrations(string $userId, ?RegistrationStatus $status = null): array
{
    return array_values(Registration::withoutBrandScope()
        ->where('registrant_user_id', $userId)
        ->when($status !== null, fn ($query) => $query->where('status', $status))
        ->orderBy('id')
        ->get()
        ->all());
}

it('gives a seat: a free system registration with one seating grant, and the person picks a place', function (): void {
    $w = crewSeatWorld();
    Mail::fake();

    app(SetCrewSeat::class)->handle($w['member'], $w['orga']->id, null);

    expect($w['member']->fresh()->seat_resource_type_id)->toBe($w['orga']->id);

    $type = RegistrationType::withoutBrandScope()->where('crew_seat_resource_type_id', $w['orga']->id)->sole();
    expect($type->name)->toBe('Crew-Sitzplatz · orga')
        ->and($type->visibility)->toBe(RegistrationVisibility::InviteOnly)
        ->and($type->settlement)->toBe(RegistrationSettlement::Free)
        ->and($type->approval)->toBe(RegistrationApproval::None)
        ->and($type->price_declaration)->toBeNull()
        ->and($type->quotas()->count())->toBe(0)
        ->and($type->grants)->toHaveCount(1)
        ->and($type->grants[0]->kind->value)->toBe('seating')
        ->and($type->grants[0]->quantity)->toBe(1)
        ->and($type->grants[0]->seatingMode->value)->toBe('pick')
        ->and($type->grants[0]->resourceTypeIds)->toBe([$w['orga']->id])
        ->and($type->isCrewSeatType())->toBeTrue()
        ->and($type->occupiesCapacity())->toBeFalse();

    $registration = crewSeatRegistrations($w['userId'])[0];
    expect($registration->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->registration_type_id)->toBe($type->id);

    // No admission: the crew ticket stays the only entry (ADR-0005), nobody is mailed.
    Mail::assertNothingSent();
    Mail::assertNothingQueued();

    $claim = seatingClaimFor($registration->id);
    expect($claim->state)->toBe(ClaimState::Unplaced)
        ->and($claim->resource_type_ids)->toBe([$w['orga']->id])
        ->and($claim->registrant_user_id)->toBe($w['userId'])
        // The marker the crew ticket finds its seat by (#803 follow-up), from the grant payload.
        ->and($claim->source)->toBe(ResourceClaim::SOURCE_CREW_SEAT);

    // The orga places are not blocked: the person picks one in the ordinary way.
    $place = $w['plan']['places'][0];
    app(AssignPlacesToRegistration::class)->handle($claim, [$place->id], AssignPlacesToRegistration::ACTOR_REGISTRANT, $w['userId']);

    expect($claim->fresh()->state)->toBe(ClaimState::Placed)
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->where('state', BookingState::Confirmed)->count())->toBe(1);
});

it('is never listed or reachable in the shop', function (): void {
    $w = crewSeatWorld();
    app(SetCrewSeat::class)->handle($w['member'], $w['orga']->id, null);

    $type = RegistrationType::withoutBrandScope()->where('crew_seat_resource_type_id', $w['orga']->id)->sole();

    expect(PublicOffers::query()->count())->toBe(0)
        ->and(PublicOffers::forEvent($w['summary']->event_id))->toBe([])
        ->and($type->publicOfferStatus()->value)->not->toBe('offered');
});

it('leaves the crew seats out of the ticket figures', function (): void {
    $w = crewSeatWorld();
    app(SetCrewSeat::class)->handle($w['member'], $w['orga']->id, null);

    $snapshot = app(PublicTicketStats::class)->snapshot($w['brand']->id, $w['summary']->event_id);
    expect($snapshot['types'])->toBe([]);

    $registrations = Registration::withoutBrandScope()->where('event_id', $w['summary']->event_id);
    $stats = app(EventRegistrationStats::class)->forEvent($registrations, $w['summary']->event_id);
    expect($stats['types'])->toBe([])
        ->and(array_sum($stats['counts']))->toBe(0);
});

it('changes the category: the old registration is cancelled and its place freed, a new one made', function (): void {
    $w = crewSeatWorld();
    $action = app(SetCrewSeat::class);
    $action->handle($w['member'], $w['orga']->id, null);
    $old = crewSeatRegistrations($w['userId'])[0];
    $claim = seatingClaimFor($old->id);
    app(AssignPlacesToRegistration::class)->handle($claim, [$w['plan']['places'][0]->id], AssignPlacesToRegistration::ACTOR_REGISTRANT, $w['userId']);

    $action->handle($w['member']->refresh(), $w['lounge']->id, null);

    $registrations = crewSeatRegistrations($w['userId']);
    expect($registrations)->toHaveCount(2)
        ->and($old->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($claim->fresh()->state)->toBe(ClaimState::Released)
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->where('state', BookingState::Confirmed)->count())->toBe(0);

    $live = crewSeatRegistrations($w['userId'], RegistrationStatus::Confirmed);
    expect($live)->toHaveCount(1)
        ->and(RegistrationType::withoutBrandScope()->findOrFail($live[0]->registration_type_id)->name)->toBe('Crew-Sitzplatz · lounge')
        ->and(seatingClaimFor($live[0]->id)->resource_type_ids)->toBe([$w['lounge']->id]);
});

it('takes the seat back: the registration is cancelled and the place is free again', function (): void {
    $w = crewSeatWorld();
    $action = app(SetCrewSeat::class);
    $action->handle($w['member'], $w['orga']->id, null);
    $registration = crewSeatRegistrations($w['userId'])[0];
    $claim = seatingClaimFor($registration->id);
    app(AssignPlacesToRegistration::class)->handle($claim, [$w['plan']['places'][0]->id], AssignPlacesToRegistration::ACTOR_REGISTRANT, $w['userId']);

    $action->handle($w['member']->refresh(), null, null);

    expect($w['member']->fresh()->seat_resource_type_id)->toBeNull()
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($claim->fresh()->state)->toBe(ClaimState::Released)
        ->and(ResourceBooking::withoutBrandScope()->where('claim_id', $claim->id)->where('state', BookingState::Confirmed)->count())->toBe(0);

    // Somebody else can sit there now.
    $other = (string) Str::ulid();
    $otherRegistration = seatingConfirm($w['summary']->event_id, $w['brand']->id, [seatingGrantPayload([$w['orga']->id])], registrantUserId: $other);
    app(AssignPlacesToRegistration::class)->handle(seatingClaimFor($otherRegistration), [$w['plan']['places'][0]->id], AssignPlacesToRegistration::ACTOR_REGISTRANT, $other);
    expect(seatingClaimFor($otherRegistration)->fresh()->state)->toBe(ClaimState::Placed);
});

it('releases the seat when the person is removed from the crew', function (): void {
    $w = crewSeatWorld();
    app(SetCrewSeat::class)->handle($w['member'], $w['orga']->id, null);
    $registration = crewSeatRegistrations($w['userId'])[0];
    $claim = seatingClaimFor($registration->id);
    app(AssignPlacesToRegistration::class)->handle($claim, [$w['plan']['places'][0]->id], AssignPlacesToRegistration::ACTOR_REGISTRANT, $w['userId']);

    app(RemoveCrewMember::class)->handle($w['member']->refresh());

    expect(CrewMember::withoutBrandScope()->count())->toBe(0)
        ->and($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($claim->fresh()->state)->toBe(ClaimState::Released);
});

it('is idempotent: the same category twice, and a replayed event, create nothing twice', function (): void {
    $w = crewSeatWorld();
    $action = app(SetCrewSeat::class);

    Event::fake([CrewSeatGranted::class, CrewSeatRevoked::class]);
    $action->handle($w['member'], $w['orga']->id, null);
    $action->handle($w['member']->refresh(), $w['orga']->id, null);
    $action->handle($w['member']->refresh(), null, null);
    $action->handle($w['member']->refresh(), null, null);
    Event::assertDispatchedTimes(CrewSeatGranted::class, 1);
    Event::assertDispatchedTimes(CrewSeatRevoked::class, 1);

    // The listeners again, as a replay: one live registration at most.
    $granted = new CrewSeatGranted($w['brand']->id, $w['summary']->event_id, $w['userId'], $w['orga']->id, 'orga');
    app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(GrantCrewSeat::class, $granted->brandId, $granted->eventId, $granted->userId, $granted->resourceTypeId, $granted->resourceTypeName);
    app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(GrantCrewSeat::class, $granted->brandId, $granted->eventId, $granted->userId, $granted->resourceTypeId, $granted->resourceTypeName);

    expect(crewSeatRegistrations($w['userId'], RegistrationStatus::Confirmed))->toHaveCount(1)
        ->and(RegistrationType::withoutBrandScope()->where('crew_seat_resource_type_id', $w['orga']->id)->count())->toBe(1);
});

it('refuses a category that is not a seating category of the event', function (): void {
    $w = crewSeatWorld();
    $booth = ResourceType::factory()->forEvent($w['summary']->event_id)->create(['mode' => CapacityMode::Quantity, 'slug' => 'booth']);
    $foreign = ResourceType::factory()->forEvent((string) Str::ulid())->create(['slug' => 'foreign']);
    $action = app(SetCrewSeat::class);

    foreach ([$booth->id, $foreign->id, (string) Str::ulid()] as $id) {
        expect(fn () => $action->handle($w['member'], $id, null))->toThrow(SeatCategoryGone::class);
    }

    expect($w['member']->fresh()->seat_resource_type_id)->toBeNull()
        ->and(Registration::withoutBrandScope()->count())->toBe(0);
});

it('a seat claim exists once the person is crew with a seat and Resources is off: nothing is claimed', function (): void {
    $brand = $this->withBrand();
    $summary = staffingSummary();
    $orga = ResourceType::factory()->forEvent($summary->event_id)->create(['name' => 'orga', 'slug' => 'orga']);
    $userId = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $userId, 'display_name' => 'Ada', 'username' => 'ada', 'email' => 'ada@x.test']);
    StafferMembership::query()->create(['user_id' => $userId]);
    $member = app(AddCrewMember::class)->handle($summary, $userId, null);

    // Resources is not active for the brand: it has no categories, so the seat is refused.
    expect(fn () => app(SetCrewSeat::class)->handle($member, $orga->id, null))->toThrow(SeatCategoryGone::class)
        ->and(ResourceClaim::withoutBrandScope()->count())->toBe(0)
        ->and($brand->id)->not->toBeEmpty();
});

describe('console', function (): void {
    function crewSeatConsole(): array
    {
        $w = crewSeatWorld();
        test()->activateModule('staffing', $w['brand']);
        [$operator, $admin] = staffingConsoleOperator($w['brand']);
        [, $reader] = staffingConsoleOperator($w['brand'], ['platform.access-admin', 'staffing.view-roster'], $operator);

        return $w + ['base' => "http://{$operator->admin_host}/admin/events/{$w['summary']->event_id}/staffing/crew", 'admin' => $admin, 'reader' => $reader];
    }

    it('offers the event categories and each row\'s seat on the crew list', function (): void {
        $w = crewSeatConsole();
        app(SetCrewSeat::class)->handle($w['member'], $w['orga']->id, null);

        $this->actingAs($w['admin'])->get($w['base'])->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/staffing/Crew')
                ->has('seatCategories', 2)
                ->where('seatCategories.0.name', 'orga')
                ->where('members.0.seatResourceTypeId', $w['orga']->id));
    });

    it('sets and takes back one seat', function (): void {
        $w = crewSeatConsole();
        $url = "{$w['base']}/{$w['member']->id}/seat";

        $this->actingAs($w['admin'])->put($url, ['resourceTypeId' => $w['orga']->id])->assertRedirect()->assertSessionHasNoErrors();
        expect($w['member']->fresh()->seat_resource_type_id)->toBe($w['orga']->id)
            ->and(crewSeatRegistrations($w['userId'], RegistrationStatus::Confirmed))->toHaveCount(1);
        expect(DB::table('audit_log_entries')->where('action', 'staffing.crew-seat-granted')->count())->toBe(1);

        $this->actingAs($w['admin'])->put($url, ['resourceTypeId' => ''])->assertRedirect()->assertSessionHasNoErrors();
        expect($w['member']->fresh()->seat_resource_type_id)->toBeNull()
            ->and(crewSeatRegistrations($w['userId'], RegistrationStatus::Confirmed))->toHaveCount(0);
        expect(DB::table('audit_log_entries')->where('action', 'staffing.crew-seat-revoked')->count())->toBe(1);

        $this->actingAs($w['admin'])->put($url, ['resourceTypeId' => (string) Str::ulid()])->assertSessionHasErrors('resourceTypeId');
    });

    it('gives a seat to the selected rows in one go, all or none', function (): void {
        $w = crewSeatConsole();
        $second = (string) Str::ulid();
        StafferProfile::query()->create(['id' => $second, 'display_name' => 'Bob', 'username' => 'bob', 'email' => 'bob@x.test']);
        StafferMembership::query()->create(['user_id' => $second]);
        $other = app(AddCrewMember::class)->handle($w['summary'], $second, null);

        $this->actingAs($w['admin'])->post("{$w['base']}/seats", ['memberIds' => [$w['member']->id, $other->id], 'resourceTypeId' => $w['orga']->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        expect(CrewMember::withoutBrandScope()->whereNotNull('seat_resource_type_id')->count())->toBe(2)
            ->and(Registration::withoutBrandScope()->where('status', RegistrationStatus::Confirmed)->count())->toBe(2);

        $this->actingAs($w['admin'])->post("{$w['base']}/seats", ['memberIds' => [$w['member']->id, $other->id], 'resourceTypeId' => (string) Str::ulid()])
            ->assertSessionHasErrors('resourceTypeId');
        expect(CrewMember::withoutBrandScope()->where('seat_resource_type_id', $w['orga']->id)->count())->toBe(2);

        $this->actingAs($w['admin'])->post("{$w['base']}/seats", ['memberIds' => [$w['member']->id, (string) Str::ulid()], 'resourceTypeId' => $w['lounge']->id])
            ->assertNotFound();
        expect(CrewMember::withoutBrandScope()->where('seat_resource_type_id', $w['lounge']->id)->count())->toBe(0);

        $this->actingAs($w['admin'])->post("{$w['base']}/seats", ['memberIds' => [], 'resourceTypeId' => $w['orga']->id])->assertSessionHasErrors('memberIds');
    });

    it('is 404 for a row of another event and 403 without manage-assignments', function (): void {
        $w = crewSeatConsole();
        $other = staffingSummary();
        $otherBase = str_replace($w['summary']->event_id, $other->event_id, $w['base']);

        $this->actingAs($w['admin'])->put("{$otherBase}/{$w['member']->id}/seat", ['resourceTypeId' => $w['orga']->id])->assertNotFound();
        $this->actingAs($w['reader'])->put("{$w['base']}/{$w['member']->id}/seat", ['resourceTypeId' => $w['orga']->id])->assertForbidden();
        $this->actingAs($w['reader'])->post("{$w['base']}/seats", ['memberIds' => [$w['member']->id], 'resourceTypeId' => $w['orga']->id])->assertForbidden();
        expect($w['member']->fresh()->seat_resource_type_id)->toBeNull()
            ->and(Registration::withoutBrandScope()->count())->toBe(0);
    });

    it('refuses the Action to a person without the capability', function (): void {
        $w = crewSeatConsole();

        $this->actingAs($w['reader']);
        expect(fn () => app(ActionDispatcher::class)->dispatch(SetCrewSeat::class, $w['member'], $w['orga']->id, null))->toThrow(AuthorizationDenied::class);
    });
});

it('sets the seat through the token API and names the token in the audit', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'event' => $event, 'member' => $user] = staffingApiWorld();
    $this->activateModule('resources', $brand);
    $summary = EventSummary::query()->where('event_id', $event->getKey())->sole();
    seatingWindow($summary->event_id, $brand->id);
    $orga = ResourceType::factory()->forEvent($summary->event_id)->create(['name' => 'orga', 'slug' => 'orga']);
    $headers = apiHeaders($secret);
    $id = $this->postJson(staffingApiPath($event, 'crew'), ['userId' => $user], $headers)->json('data.id');

    $this->putJson(staffingApiPath($event, "crew/{$id}/seat"), ['resourceTypeId' => $orga->id], $headers)
        ->assertOk()->assertJsonPath('data.seatResourceTypeId', $orga->id);
    $this->getJson(staffingApiPath($event, 'crew'), $headers)
        ->assertOk()->assertJsonPath('data.seatCategories.0.name', 'orga')->assertJsonPath('data.members.0.seatResourceTypeId', $orga->id);
    expect(crewSeatRegistrations($user, RegistrationStatus::Confirmed))->toHaveCount(1);
    expect(DB::table('audit_log_entries')->where('action', 'staffing.crew-seat-granted')->sole()->actor_type)->toBe('api_token');

    $this->putJson(staffingApiPath($event, "crew/{$id}/seat"), ['resourceTypeId' => (string) Str::ulid()], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('resourceTypeId');
    $this->putJson(staffingApiPath($event, "crew/{$id}/seat"), ['resourceTypeId' => null], $headers)
        ->assertOk()->assertJsonPath('data.seatResourceTypeId', null);
    expect(crewSeatRegistrations($user, RegistrationStatus::Confirmed))->toHaveCount(0);
});

it('refuses the API write without manage-assignments', function (): void {
    ['secret' => $secret, 'event' => $event, 'member' => $user] = staffingApiWorld(['staffing.view-roster']);
    $member = app(AddCrewMember::class)->handle(EventSummary::query()->where('event_id', $event->getKey())->sole(), $user, null);

    $this->putJson(staffingApiPath($event, "crew/{$member->id}/seat"), ['resourceTypeId' => null], apiHeaders($secret))->assertForbidden();
    expect($member->fresh()->seat_resource_type_id)->toBeNull();
});
