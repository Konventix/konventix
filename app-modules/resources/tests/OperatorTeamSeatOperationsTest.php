<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\AssignPlacesToRegistration;
use Konventix\Resources\Actions\PlaceClaimForOperator;
use Konventix\Resources\Actions\ReleaseSeatForOperator;
use Konventix\Resources\Actions\TransferResourceBooking;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;

/**
 * R15 (addendum §1): `Support\OnBehalfCapability` is gone and `Actor::can()`
 * resolves brand-team and operator-team grants on the console. Capabilities
 * live on two teams — the brand's own (a brand's seating desk) and the
 * operator's (the console's operator admins, whose roles are keyed to the
 * operator id) — and a holder on either keeps every seat operation: move,
 * release and place, the last through the registration-level pick path, and
 * the pick path itself (`AssignPlacesToRegistration` in operator mode) as an
 * operator-team holder. Every operator Action also refuses a change
 * attributed to another person than the actor. (The old "admin of another
 * operator" case is gone with the class: one
 * operator per instance, cross-operator isolation is never a requirement.)
 *
 * Helper prefixed `teamSeat`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/**
 * A placed one-seat claim on A-01, a free B-03 and the plan's brand.
 *
 * @return array{0: ResourceClaim, 1: ResourceBooking, 2: Konventix\Resources\Models\Resource, 3: Konventix\Resources\Models\Resource}
 */
function teamSeatScene(Brand $brand): array
{
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => now()]);
    $a1 = seatingPlaceRow($plan, $type, 'A-01');
    $b3 = seatingPlaceRow($plan, $type, 'B-03');
    $registrationId = (string) Str::ulid();
    $claim = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    $booking = seatingBooking($a1, seatingWindow($eventId), $registrationId, $claim);

    return [$claim, $booking, $a1, $b3];
}

it('lets a holder on the operator team move, release and place through the dispatcher', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$operator, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf', 'resources.release-bookings']);
    [$claim, $booking, $a1, $b3] = teamSeatScene($brand);
    resourcesConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);
    $userId = (string) $admin->getKey();

    $moved = $dispatcher->dispatch(TransferResourceBooking::class, $booking, $b3, $userId);

    expect($moved->resource_id)->toBe($b3->id)
        ->and($booking->refresh()->state)->toBe(BookingState::Released);

    $dispatcher->dispatch(ReleaseSeatForOperator::class, $moved, $userId);

    expect($moved->refresh()->state)->toBe(BookingState::Released)
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced);

    $dispatcher->dispatch(PlaceClaimForOperator::class, $claim, new OperatorPlacementData([['admissionId' => null, 'placeId' => $a1->id]], []), $userId);

    expect($claim->refresh()->state)->toBe(ClaimState::Placed);
});

it('lets a holder on the brand team release a seat as a brand user', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$operator] = seatingOperator();
    [$claim, $booking] = teamSeatScene($brand);
    $user = brandConsoleUser($brand, ['platform.access-admin', 'resources.view-resources', 'resources.release-bookings']);
    resourcesConsoleSignIn($operator, $user, $brand->getKey());

    app(ActionDispatcher::class)->dispatch(ReleaseSeatForOperator::class, $booking, (string) $user->getKey());

    expect($booking->refresh()->state)->toBe(BookingState::Released)
        ->and($claim->refresh()->state)->toBe(ClaimState::Unplaced);
});

it('lets a holder on the operator team place a registration through the operator pick path, dispatched', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$operator, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf']);
    $eventId = seatingEvent($brand);
    $type = seatingCategory($eventId);
    $plan = seatingPlan($eventId, ['published_at' => now()]);
    $a = seatingPlace($type->id, 'A-01');
    seatingSave($plan, seatingDocument([$a]));
    seatingWindow($eventId);
    $claim = seatingClaim($eventId, (string) Str::ulid(), (string) Str::ulid(), [$type->id]);
    resourcesConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(AssignPlacesToRegistration::class, $claim, [$a['id']], AssignPlacesToRegistration::ACTOR_OPERATOR, (string) $admin->getKey());

    expect($claim->fresh()->state)->toBe(ClaimState::Placed);
});

it('refuses a seat operation attributed to another person than the actor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    [$operator, $admin] = seatingOperator(['platform.access-admin', 'resources.view-resources', 'resources.book-on-behalf', 'resources.release-bookings']);
    [$claim, $booking, $a1, $b3] = teamSeatScene($brand);
    resourcesConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);
    $someoneElse = (string) Str::ulid();

    expect(fn () => $dispatcher->dispatch(TransferResourceBooking::class, $booking, $b3, $someoneElse))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(ReleaseSeatForOperator::class, $booking, $someoneElse))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(PlaceClaimForOperator::class, $claim, new OperatorPlacementData([['admissionId' => null, 'placeId' => $a1->id]], []), $someoneElse))->toThrow(AuthorizationDenied::class);

    expect($booking->refresh()->state)->toBe(BookingState::Confirmed)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed);
});
