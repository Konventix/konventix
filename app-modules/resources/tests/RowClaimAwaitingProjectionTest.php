<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Registration\Events\RegistrationApproved;
use Konventix\Registration\Events\RegistrationAwaitingDeferredSettlement;
use Konventix\Resources\Actions\SetRowClaimAwaiting;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Models\ResourceClaim;

/**
 * What a row ticket's registration still waits for, on the claim (#614,
 * design §8; `resource_claims.awaiting`, `awaiting_since`, `settlement_due_on`):
 * written by the checkout's hold, carried on by Registration's approval,
 * deferral and confirmation events, read by the organiser's pending list.
 * Through the real listeners. The projection only shows an open payment — it
 * never releases a row.
 *
 * Helper names prefixed `rowAwaiting*` (Pest helpers are process-global).
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
    $this->travelTo(CarbonImmutable::parse('2027-05-01 12:00:00', 'UTC'));
    $this->eventId = (string) Str::ulid();
    seatingWindow($this->eventId, $this->brand->id);
    $this->type = seatingCategory($this->eventId);
    $this->plan = seatingPlan($this->eventId, ['published_at' => now()]);
    seatingRowOfPlaces($this->plan, $this->type, 8, 'Reihe 3');
});

/** Holds the row the way the checkout does and returns the claim. */
function rowAwaitingHold(object $test, bool $clocked, bool $awaitingApproval): ResourceClaim
{
    $request = seatingRowHoldRequest($test->brand->id, $test->eventId, [$test->type->id], 6, 8, $clocked, $awaitingApproval);
    $result = seatingHoldRow($request);

    return ResourceClaim::withoutBrandScope()->findOrFail($result?->claimId);
}

function rowAwaitingDeferred(object $test, ResourceClaim $claim, string $provider, ?string $dueOn = null, ?string $since = null): void
{
    event(new RegistrationAwaitingDeferredSettlement(
        registrationId: $claim->registration_id,
        brandId: $test->brand->id,
        eventId: $test->eventId,
        registrationTypeId: (string) Str::ulid(),
        registrantUserId: (string) Str::ulid(),
        provider: $provider,
        grants: [seatingRowGrantPayload([$test->type->id], 6, 8)],
        awaitingSince: $since ?? now()->toIso8601String(),
        dueOn: $dueOn,
    ));
}

it('writes what the hold waits for: an application, an invoice, nothing for an ordinary checkout', function (): void {
    $application = rowAwaitingHold($this, clocked: false, awaitingApproval: true);

    // A second row for the other two.
    seatingRowOfPlaces($this->plan, $this->type, 8, 'Reihe 4');
    $invoice = rowAwaitingHold($this, clocked: false, awaitingApproval: false);

    seatingRowOfPlaces($this->plan, $this->type, 8, 'Reihe 5');
    $checkout = rowAwaitingHold($this, clocked: true, awaitingApproval: false);

    expect($application->awaiting)->toBe(RowAwaiting::Approval)
        ->and($application->awaiting_since?->toIso8601String())->toBe('2027-05-01T12:00:00+00:00')
        ->and($invoice->awaiting)->toBe(RowAwaiting::Invoice)
        ->and($checkout->awaiting)->toBeNull()
        ->and($checkout->awaiting_since)->toBeNull();
});

it('ends an application with the approval, and leaves the payment to the sweeps that already end it', function (): void {
    $claim = rowAwaitingHold($this, clocked: false, awaitingApproval: true);

    event(new RegistrationApproved($claim->registration_id, (string) Str::ulid(), now()->toIso8601String()));

    $claim->refresh();
    expect($claim->awaiting)->toBeNull()
        ->and($claim->awaiting_since)->toBeNull();
});

it('names an unpaid bank transfer with its due day, and an unpaid door payment without one', function (): void {
    seatingRowOfPlaces($this->plan, $this->type, 8, 'Reihe 4');
    $transfer = rowAwaitingHold($this, clocked: true, awaitingApproval: false);
    $door = rowAwaitingHold($this, clocked: true, awaitingApproval: false);

    rowAwaitingDeferred($this, $transfer, 'bank_transfer', '2027-05-08', '2027-05-01T12:00:00+00:00');
    // The door has no deadline: a day that came along would not be shown.
    rowAwaitingDeferred($this, $door, 'on_site', '2027-05-08');

    $transfer->refresh();
    $door->refresh();

    expect($transfer->awaiting)->toBe(RowAwaiting::BankTransfer)
        ->and($transfer->settlement_due_on?->toDateString())->toBe('2027-05-08')
        ->and($transfer->awaiting_since?->toIso8601String())->toBe('2027-05-01T12:00:00+00:00')
        ->and($door->awaiting)->toBe(RowAwaiting::OnSite)
        ->and($door->settlement_due_on)->toBeNull();
});

it('takes an application that was approved after the payer chose a transfer from "approval" to the transfer', function (): void {
    $claim = rowAwaitingHold($this, clocked: false, awaitingApproval: true);

    // Registration announces the deferral on approval: approved first, then announced.
    event(new RegistrationApproved($claim->registration_id, (string) Str::ulid(), now()->toIso8601String()));
    rowAwaitingDeferred($this, $claim, 'bank_transfer', '2027-05-10');

    $claim->refresh();
    expect($claim->awaiting)->toBe(RowAwaiting::BankTransfer)
        ->and($claim->settlement_due_on?->toDateString())->toBe('2027-05-10');
});

it('clears everything when the registration is confirmed, whichever way it got there', function (): void {
    seatingRowOfPlaces($this->plan, $this->type, 8, 'Reihe 4');
    $claim = rowAwaitingHold($this, clocked: true, awaitingApproval: false);
    rowAwaitingDeferred($this, $claim, 'bank_transfer', '2027-05-08');
    $invoice = rowAwaitingHold($this, clocked: false, awaitingApproval: false);

    // The money was booked for the transfer; the invoice type confirmed in the submission.
    seatingConfirm($this->eventId, $this->brand->id, [seatingRowGrantPayload([$this->type->id], 6, 8)], $claim->registration_id);
    seatingConfirm($this->eventId, $this->brand->id, [seatingRowGrantPayload([$this->type->id], 6, 8)], $invoice->registration_id);

    foreach ([$claim, $invoice] as $held) {
        $held->refresh();
        expect($held->awaiting)->toBeNull()
            ->and($held->awaiting_since)->toBeNull()
            ->and($held->settlement_due_on)->toBeNull();
    }
});

it('ignores a provider it does not know and a registration without a row claim', function (): void {
    $claim = rowAwaitingHold($this, clocked: false, awaitingApproval: true);

    rowAwaitingDeferred($this, $claim, 'carrier_pigeon', '2027-05-08');
    event(new RegistrationApproved((string) Str::ulid(), (string) Str::ulid(), now()->toIso8601String()));

    expect($claim->refresh()->awaiting)->toBe(RowAwaiting::Approval)
        ->and($claim->settlement_due_on)->toBeNull();
});

it('does not touch a claim that was released', function (): void {
    $claim = rowAwaitingHold($this, clocked: false, awaitingApproval: true);
    $claim->forceFill(['state' => ClaimState::Released])->save();

    rowAwaitingDeferred($this, $claim, 'bank_transfer', '2027-05-08');

    expect($claim->refresh()->awaiting)->toBe(RowAwaiting::Approval);
});

it('never releases a row by itself: an overdue transfer keeps every place until a person cancels the order', function (): void {
    $claim = rowAwaitingHold($this, clocked: true, awaitingApproval: false);
    rowAwaitingDeferred($this, $claim, 'bank_transfer', '2027-05-02');

    // A fortnight past the due day, and every sweep the module owns has run.
    $this->travelTo(CarbonImmutable::parse('2027-05-16 12:00:00', 'UTC'));
    $this->artisan('resources:expire-holds')->assertSuccessful();
    $this->artisan('resources:remind-row-seats')->assertSuccessful();

    expect(seatingClaimBookings($claim->id))->toHaveCount(8)
        ->and($claim->refresh()->state)->toBe(ClaimState::Placed)
        ->and($claim->awaiting)->toBe(RowAwaiting::BankTransfer);
});

it('lets the system write the projection and nobody else, as the claim fulfilment\'s actor', function (): void {
    resourcesAssertDenied(SetRowClaimAwaiting::class, (string) Str::ulid(), null, null);

    $claim = rowAwaitingHold($this, clocked: false, awaitingApproval: true);

    $writers = resourcesActorsWriting(['resource_claims'], fn () => event(new RegistrationApproved($claim->registration_id, (string) Str::ulid(), now()->toIso8601String())));

    expect($writers)->toBe(['resources:claim-fulfilment']);
});
