<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceClaim;

/**
 * ADR-0071 point 4: the one amendment to "pick after confirmation" — a
 * registration awaiting a transfer or a payment at the entrance picks its
 * place now and loses it only on cancellation. Release paths unchanged.
 *
 * Helper names prefixed `deferredSeat*` (.ai/rules/tests.md).
 *
 * @param  list<array<string, mixed>>  $grants
 */
function deferredSeatAwaiting(string $eventId, string $brandId, string $registrantUserId, array $grants, ?string $registrationId = null): string
{
    $registrationId ??= (string) Str::ulid();

    event(new RegistrationAwaitingDeferredSettlement(
        registrationId: $registrationId,
        brandId: $brandId,
        eventId: $eventId,
        registrationTypeId: (string) Str::ulid(),
        registrantUserId: $registrantUserId,
        provider: 'on_site',
        grants: $grants,
        awaitingSince: now()->toIso8601String(),
    ));

    return $registrationId;
}

it('creates the seat claim for an awaiting registration and opens its seat pick', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    $user = User::factory()->create();

    $registrationId = deferredSeatAwaiting($eventId, $brand->id, (string) $user->getKey(), [seatingGrantPayload([$type->id])]);

    $claim = seatingClaimFor($registrationId);
    expect($claim->registrant_user_id)->toBe((string) $user->getKey())
        ->and($claim->state)->toBe(ClaimState::Unplaced);

    $this->actingAs($user)
        ->get('/my/registrations/'.$registrationId.'/seat')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('seating/Pick'));
});

it('adds nothing when the confirmation follows the payment', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    $userId = (string) Str::ulid();

    $registrationId = deferredSeatAwaiting($eventId, $brand->id, $userId, [seatingGrantPayload([$type->id])]);
    $claimId = seatingClaimFor($registrationId)->id;
    seatingConfirm($eventId, $brand->id, [seatingGrantPayload([$type->id])], $registrationId, $userId);

    // The same claim across both events, not a second one beside it.
    expect(ResourceClaim::query()->where('registration_id', $registrationId)->pluck('id')->all())->toBe([$claimId]);
});

it('keeps the one claim when the awaiting announcement arrives twice', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);
    $userId = (string) Str::ulid();

    $registrationId = deferredSeatAwaiting($eventId, $brand->id, $userId, [seatingGrantPayload([$type->id])]);
    $claimId = seatingClaimFor($registrationId)->id;
    deferredSeatAwaiting($eventId, $brand->id, $userId, [seatingGrantPayload([$type->id])], $registrationId);

    expect(ResourceClaim::query()->where('registration_id', $registrationId)->pluck('id')->all())->toBe([$claimId])
        ->and(seatingClaimFor($registrationId)->state)->toBe(ClaimState::Unplaced);
});

it('releases the claim when the awaiting registration is cancelled', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources');
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);

    $registrationId = deferredSeatAwaiting($eventId, $brand->id, (string) Str::ulid(), [seatingGrantPayload([$type->id])]);
    seatingCancelRegistration($registrationId);

    expect(seatingClaimFor($registrationId)->state)->toBe(ClaimState::Released);
});

it('creates nothing for a brand without Resources', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    seatingWindow($eventId, $brand->id);
    $type = seatingCategory($eventId);

    deferredSeatAwaiting($eventId, $brand->id, (string) Str::ulid(), [seatingGrantPayload([$type->id])]);

    expect(ResourceClaim::query()->count())->toBe(0);
});
