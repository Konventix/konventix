<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\AssignPlaceToAdmission;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Events\ResourceBookingReleased;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceType;

/**
 * The orga moves one seat to another place (#279): the old booking goes
 * back with reason `reseated`, the new one is firm in the same
 * transaction, claim, registration and ticket binding carried over.
 *
 * @return array{0: string, 1: ResourceType, 2: Plan}
 */
function transferScene(Brand $brand): array
{
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = seatingPlan($eventId, ['published_at' => now()]);

    return [$eventId, $type, $plan];
}

/**
 * A placed claim of `$quantity` seats with one confirmed booking per given place.
 *
 * @param  list<Konventix\Resources\Models\Resource>  $places
 * @return array{0: ResourceClaim, 1: list<ResourceBooking>}
 */
function transferPlacedClaim(string $eventId, ResourceType $type, array $places, int $quantity = 1): array
{
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], $quantity, ClaimState::Placed);
    $window = seatingWindow($eventId);
    $bookings = array_map(fn ($place) => seatingBooking($place, $window, $registrationId, $claim), $places);

    return [$claim, $bookings];
}

function transferAction(): TransferResourceBooking
{
    return app(TransferResourceBooking::class);
}

it('moves a seat from A-01 to B-03, frees A-01 and keeps the claim placed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [$claim, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $new = transferAction()->handle($old, $b3, $desk->id);

    expect($old->refresh()->state)->toBe(BookingState::Released)
        ->and($new->state)->toBe(BookingState::Confirmed)
        ->and($new->resource_id)->toBe($b3->id)
        ->and($new->claim_id)->toBe($claim->id)
        ->and($new->registration_id)->toBe($old->registration_id)
        ->and($new->holder_id)->toBe($old->holder_id)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed)
        ->and($claim->operator_changed_at)->not->toBeNull();
});

it('releases the old booking with the reason reseated', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    Event::fake([ResourceBookingReleased::class]);

    transferAction()->handle($old, $b3, $desk->id);

    Event::assertDispatched(ResourceBookingReleased::class, fn (ResourceBookingReleased $e): bool => $e->bookingId === $old->id && $e->reason === 'reseated');
});

it('moves only the given booking of a group of two', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $a2 = seatingPlaceRow($plan, $type, 'A-02');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [, [$first, $second]] = transferPlacedClaim($eventId, $type, [$a1, $a2], 2);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $new = transferAction()->handle($second, $b3, $desk->id);

    expect($first->refresh()->state)->toBe(BookingState::Confirmed)
        ->and($second->refresh()->state)->toBe(BookingState::Released)
        ->and($new->resource_id)->toBe($b3->id)
        ->and($new->state)->toBe(BookingState::Confirmed);
});

it('keeps the ticket binding of a ticket-bound seat', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    $managerId = (string) Str::ulid();
    $registrationId = seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id], quantity: 2)], registrantUserId: $managerId);
    $claim = seatingClaimFor($registrationId);
    $admission = seatingAdmission($registrationId, $eventId, (string) Str::ulid(), $managerId);
    $old = app(AssignPlaceToAdmission::class)->handle($claim, $admission, $a1->id, AssignPlaceToAdmission::ACTOR_REGISTRANT, $managerId);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $new = transferAction()->handle($old, $b3, $desk->id);

    expect($old->admission_id)->toBe($admission->id)
        ->and($new->admission_id)->toBe($admission->id)
        ->and($new->resource_id)->toBe($b3->id)
        ->and($old->refresh()->state)->toBe(BookingState::Released);
});

it('refuses an occupied target and changes nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    seatingOccupy($b3);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    $before = ResourceBooking::withoutBrandScope()->count();

    $errors = seatingRefusal(fn () => transferAction()->handle($old, $b3, $desk->id));

    expect($errors)->toHaveKey('placeIds')
        ->and($errors['placeIds'][0])->toContain('B-03')
        ->and($old->refresh()->state)->toBe(BookingState::Confirmed)
        ->and(ResourceBooking::withoutBrandScope()->count())->toBe($before);
});

it('refuses a target of a category the claim may not use, a blocked place and an unpublished plan', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $other = ResourceType::factory()->forEvent($eventId)->create();
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $wrongCategory = seatingPlaceRow($plan, $other, 'C-01');
    $blocked = seatingPlaceRow($plan, $type, 'D-01', ['blocked' => true]);
    $inDraft = seatingPlaceRow($plan, $type, 'E-01');
    [, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    $before = ResourceBooking::withoutBrandScope()->count();

    foreach ([[$wrongCategory, 'C-01'], [$blocked, 'D-01']] as [$target, $ref]) {
        $errors = seatingRefusal(fn () => transferAction()->handle($old, $target, $desk->id));

        expect($errors['placeIds'][0])->toContain($ref);
    }

    $plan->forceFill(['published_at' => null])->save();

    $errors = seatingRefusal(fn () => transferAction()->handle($old, $inDraft, $desk->id));

    expect($errors['placeIds'][0])->toContain('E-01')
        ->and($old->refresh()->state)->toBe(BookingState::Confirmed)
        ->and(ResourceBooking::withoutBrandScope()->count())->toBe($before);
});

it('refuses moving a booking to the place it already occupies', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    [, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $errors = seatingRefusal(fn () => transferAction()->handle($old, $a1, $desk->id));

    expect($errors['placeIds'][0])->toContain('A-01')
        ->and($old->refresh()->state)->toBe(BookingState::Confirmed);
});

it('refuses a booking that is not occupying any more', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $old->forceFill(['state' => BookingState::Released])->save();
    $desk = seatingUserWithBookOnBehalf($brand->id);

    $errors = seatingRefusal(fn () => transferAction()->handle($old, $b3, $desk->id));

    expect($errors['placeIds'][0])->toBe('This seat is no longer booked.');
});

it('refuses an actor without book-on-behalf', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $before = ResourceBooking::withoutBrandScope()->count();

    expect(fn () => transferAction()->handle($old, $b3, (string) Str::ulid()))->toThrow(AuthorizationException::class);

    expect($old->refresh()->state)->toBe(BookingState::Confirmed)
        ->and(ResourceBooking::withoutBrandScope()->count())->toBe($before);
});

it('records an audit entry with actor, registration and both refs', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [$claim, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $desk = seatingUserWithBookOnBehalf($brand->id);

    transferAction()->handle($old, $b3, $desk->id);

    $entry = AuditLogEntry::query()->where('action', 'resources.seat.reseated')->sole();

    expect($entry->actor_user_id)->toBe($desk->id)
        ->and($entry->subject_id)->toBe($claim->registration_id)
        ->and($entry->brand_id)->toBe($brand->id)
        ->and($entry->context['from_ref'])->toBe('A-01')
        ->and($entry->context['to_ref'])->toBe('B-03');
});

it('rolls the release back when the hold fails after the old seat was released', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    $before = ResourceBooking::withoutBrandScope()->count();
    ResourceBooking::creating(static fn () => throw ResourceUnavailableException::alreadyBooked('x'));

    $errors = seatingRefusal(fn () => transferAction()->handle($old, $b3, $desk->id));

    expect($errors['placeIds'][0])->toContain('B-03')
        ->and($old->refresh()->state)->toBe(BookingState::Confirmed)
        ->and(ResourceBooking::withoutBrandScope()->count())->toBe($before);
});

it('turns a deadlock while moving into a placeIds refusal naming the place', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$eventId, $type, $plan] = transferScene($brand);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    [, [$old]] = transferPlacedClaim($eventId, $type, [$a1]);
    $desk = seatingUserWithBookOnBehalf($brand->id);
    ResourceBooking::updating(static fn () => throw new DeadlockException('simulated'));

    $errors = seatingRefusal(fn () => transferAction()->handle($old, $b3, $desk->id));

    expect($errors['placeIds'][0])->toContain('B-03');
});
