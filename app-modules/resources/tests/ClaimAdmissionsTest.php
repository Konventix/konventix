<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Queries\ClaimAdmissions;

/**
 * #480: the tickets a claim may seat, minus those seated through another
 * live claim of the same registration.
 */
function claimAdmissionsScene(Brand $brand): array
{
    $eventId = seatingEventWindow($brand);
    $type = ResourceType::factory()->forEvent($eventId)->create();
    $plan = seatingPublishedPlan($eventId, $type, 3);
    $registrationId = (string) Str::ulid();
    $original = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Placed);
    $amendment = seatingClaim($eventId, $registrationId, (string) Str::ulid(), [$type->id], 1, ClaimState::Unplaced, amendmentId: (string) Str::ulid());

    return [$eventId, $plan, $original, $amendment];
}

it('keeps a ticket offered when its booking sits in a released claim', function (): void {
    [$eventId, $plan, $original, $amendment] = claimAdmissionsScene($this->withBrand());
    $ticket = seatingAdmission($original->registration_id, $eventId);
    $booking = seatingBooking($plan['places'][0], seatingWindow($eventId), $original->registration_id, $original);
    $booking->forceFill(['admission_id' => $ticket->id])->save();
    $original->forceFill(['state' => ClaimState::Released])->save();

    expect(ClaimAdmissions::for($amendment)->pluck('id')->all())->toBe([$ticket->id]);
});

it('does not offer a revoked ticket', function (): void {
    [$eventId, , $original] = claimAdmissionsScene($this->withBrand());
    $live = seatingAdmission($original->registration_id, $eventId);
    seatingAdmission($original->registration_id, $eventId, state: ResourceAdmission::STATE_REVOKED);

    expect(ClaimAdmissions::for($original)->pluck('id')->all())->toBe([$live->id]);
});

it('hides a ticket seated through the other live claim and orders by id', function (): void {
    [$eventId, $plan, $original, $amendment] = claimAdmissionsScene($this->withBrand());
    $first = seatingAdmission($original->registration_id, $eventId);
    $second = seatingAdmission($original->registration_id, $eventId);
    $booking = seatingBooking($plan['places'][0], seatingWindow($eventId), $original->registration_id, $original);
    $booking->forceFill(['admission_id' => $first->id])->save();

    expect(ClaimAdmissions::for($amendment)->pluck('id')->all())->toBe([$second->id])
        ->and(ClaimAdmissions::for($original)->pluck('id')->all())->toBe([$first->id, $second->id]);
});

it('answers forClaims exactly as for() does per claim', function (): void {
    [$eventId, $plan, $original, $amendment] = claimAdmissionsScene($this->withBrand());
    $first = seatingAdmission($original->registration_id, $eventId);
    seatingAdmission($original->registration_id, $eventId);
    $booking = seatingBooking($plan['places'][0], seatingWindow($eventId), $original->registration_id, $original);
    $booking->forceFill(['admission_id' => $first->id])->save();

    $batched = ClaimAdmissions::forClaims(collect([$original, $amendment]));

    expect($batched[$original->id]->pluck('id')->all())->toBe(ClaimAdmissions::for($original)->pluck('id')->all())
        ->and($batched[$amendment->id]->pluck('id')->all())->toBe(ClaimAdmissions::for($amendment)->pluck('id')->all())
        ->and($batched)->toHaveCount(2);
});
