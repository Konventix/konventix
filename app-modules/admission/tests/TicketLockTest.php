<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Actions\ClaimAdmission;
use Konventix\Admission\Actions\IssueAdmissionClaimLink;
use Konventix\Admission\Actions\IssueCrewAdmission;
use Konventix\Admission\Actions\RotateEntranceSigningKey;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionLocked;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Admission\Exceptions\AdmissionLockedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Tokens\ClaimLinkUrl;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Identity\Models\User;
use Konventix\Platform\Events\AdmissionLockReleased;
use Konventix\Platform\Events\AdmissionLockRequested;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationQuantityReduced;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Staffing\Events\AssignmentReleased;

/**
 * Ticket locks (D-ADM-08, ADR-0085): set and released by the Platform
 * request events an origin module dispatches, refusing every holder change
 * with the origin's own words, and released — never refused — by every
 * revocation. The listeners are registered at boot, so these tests dispatch
 * the real events. Helpers prefixed `lockTest*` (.ai/rules/tests.md).
 */
function lockTestRequest(Admission $admission, array $overrides = []): AdmissionLockRequested
{
    return new AdmissionLockRequested(...array_merge([
        'admissionId' => $admission->id,
        'brandId' => $admission->brand_id,
        'eventId' => $admission->event_id,
        'holderUserId' => (string) $admission->holder_user_id,
        'originModule' => 'competition',
        'reason' => 'competition_entry',
        'referenceId' => (string) Str::ulid(),
        'label' => 'die Anmeldung zu „CS2 5on5“',
    ], $overrides));
}

function lockTestHeldTicket(?string $buyerUserId = null, ?string $holderUserId = null): Admission
{
    return Admission::factory()->forRegistration((string) Str::ulid())->assigned($holderUserId)->create([
        'buyer_user_id' => $buyerUserId ?? (string) Str::ulid(),
    ]);
}

it('locks a held ticket on request, once, and says so after commit', function (): void {
    $this->withBrand();
    $ticket = lockTestHeldTicket();
    Event::fake([AdmissionLocked::class, AdmissionUnlocked::class]);
    $request = lockTestRequest($ticket);

    event($request);
    event(lockTestRequest($ticket, ['referenceId' => $request->referenceId, 'label' => 'die Anmeldung zu „CS2 5on5 Finale“']));

    $locks = AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->get();

    expect($locks)->toHaveCount(1)
        ->and($locks->first()->brand_id)->toBe($ticket->brand_id)
        ->and($locks->first()->origin_module)->toBe('competition')
        ->and($locks->first()->reference_id)->toBe($request->referenceId)
        // A repeat refreshes the wording, it is not a second lock.
        ->and($locks->first()->label)->toBe('die Anmeldung zu „CS2 5on5 Finale“');

    Event::assertDispatchedTimes(AdmissionLocked::class, 1);
    Event::assertDispatched(AdmissionLocked::class, fn (AdmissionLocked $e): bool => $e->admissionId === $ticket->id
        && $e->lockId === $locks->first()->id
        && $e->eventId === $ticket->event_id
        && $e->holderUserId === $ticket->holder_user_id
        && $e->referenceId === $request->referenceId);
    Event::assertNotDispatched(AdmissionUnlocked::class);
});

it('keeps one lock per origin record, so two entries on one ticket are two locks', function (): void {
    $this->withBrand();
    $ticket = lockTestHeldTicket();

    event(lockTestRequest($ticket));
    event(lockTestRequest($ticket));
    event(lockTestRequest($ticket, ['originModule' => 'commerce', 'reason' => 'pickup_order', 'label' => 'die Vorbestellung 4711']));

    expect(AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->count())->toBe(3);
});

it('copies the brand off the admission when the request comes from another brand\'s request', function (): void {
    $this->withBrand();
    $ticket = lockTestHeldTicket();
    $this->withBrand(Brand::factory()->create());

    event(lockTestRequest($ticket));

    expect(AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->value('brand_id'))->toBe($ticket->brand_id);
});

it('refuses to lock a ticket that is not the named person\'s valid ticket of that event and brand', function (array $overrides, Closure $prepare): void {
    $this->withBrand();
    $ticket = lockTestHeldTicket();
    $prepare($ticket);
    Event::fake([AdmissionLocked::class, AdmissionUnlocked::class]);

    $request = lockTestRequest($ticket, $overrides);
    event($request);

    expect(AdmissionLock::withoutBrandScope()->count())->toBe(0);
    Event::assertNotDispatched(AdmissionLocked::class);
    Event::assertDispatched(AdmissionUnlocked::class, fn (AdmissionUnlocked $e): bool => $e->reason === 'refused'
        && $e->lockId === null
        && $e->admissionId === $request->admissionId
        && $e->referenceId === $request->referenceId
        && $e->originModule === 'competition'
        && $e->lockReason === 'competition_entry'
        && $e->eventId === $request->eventId);
})->with([
    'handed to someone else' => [['holderUserId' => '01JZZZZZZZZZZZZZZZZZZZZZZZ'], fn (Admission $a) => null],
    'revoked' => [[], fn (Admission $a) => $a->forceFill(['state' => AdmissionState::Revoked])->save()],
    'another event' => [['eventId' => '01JZZZZZZZZZZZZZZZZZZZZZZZ'], fn (Admission $a) => null],
    'another brand' => [['brandId' => '01JZZZZZZZZZZZZZZZZZZZZZZZ'], fn (Admission $a) => null],
    'unknown' => [['admissionId' => '01JZZZZZZZZZZZZZZZZZZZZZZZ'], fn (Admission $a) => null],
]);

it('releases every lock of a reference, or one admission\'s, and announces each', function (): void {
    $this->withBrand();
    $captain = lockTestHeldTicket();
    $member = lockTestHeldTicket();
    $otherEntry = lockTestHeldTicket();
    $reference = (string) Str::ulid();
    event(lockTestRequest($captain, ['referenceId' => $reference]));
    event(lockTestRequest($member, ['referenceId' => $reference]));
    event(lockTestRequest($otherEntry));
    Event::fake([AdmissionUnlocked::class]);

    // One member leaves the team: only their ticket is freed.
    event(new AdmissionLockReleased($member->brand_id, 'competition', $reference, $member->id));

    expect(AdmissionLock::withoutBrandScope()->where('admission_id', $member->id)->exists())->toBeFalse()
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $captain->id)->exists())->toBeTrue();

    // The entry is withdrawn: everything under the reference goes.
    event(new AdmissionLockReleased($captain->brand_id, 'competition', $reference));
    // Nothing left to release: a replay says nothing.
    event(new AdmissionLockReleased($captain->brand_id, 'competition', $reference));

    expect(AdmissionLock::withoutBrandScope()->where('reference_id', $reference)->exists())->toBeFalse()
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $otherEntry->id)->exists())->toBeTrue();

    Event::assertDispatchedTimes(AdmissionUnlocked::class, 2);
    Event::assertDispatched(AdmissionUnlocked::class, fn (AdmissionUnlocked $e): bool => $e->admissionId === $captain->id
        && $e->reason === 'released'
        && $e->revocationReasonCode === null
        && $e->holderUserId === $captain->holder_user_id
        && $e->referenceId === $reference);
});

it('refuses taking a locked ticket back and names what holds it', function (): void {
    $this->withBrand();
    $buyer = User::factory()->create();
    $ticket = lockTestHeldTicket($buyer->id);
    event(lockTestRequest($ticket));

    expect(fn () => app(UnassignHolder::class)->handle($ticket, UnassignHolder::ACTOR_MANAGER, $buyer->id, UnassignHolder::REASON_MANAGER))
        ->toThrow(AdmissionLockedException::class, 'This ticket is locked by die Anmeldung zu „CS2 5on5“, so its holder cannot change.');

    expect($ticket->fresh()->holder_user_id)->not->toBeNull();
});

it('refuses naming a holder, claiming and offering a locked ticket', function (): void {
    $this->withBrand();
    $buyer = User::factory()->create();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->create([
        'holder_user_id' => null,
        'buyer_user_id' => $buyer->id,
    ]);
    $link = app(IssueAdmissionClaimLink::class)->handle($ticket);
    // No request path locks a ticket nobody holds; the guards hold anyway.
    AdmissionLock::factory()->forAdmission($ticket)->create(['label' => 'die Vorbestellung 4711']);
    $claimant = User::factory()->create();

    expect(fn () => app(AssignHolder::class)->handle($ticket, $buyer->id, AssignHolder::ACTOR_MANAGER, $buyer->id))
        ->toThrow(AdmissionLockedException::class, 'die Vorbestellung 4711')
        ->and(fn () => app(ClaimAdmission::class)->handle($link->id, $claimant->id))
        ->toThrow(AdmissionLockedException::class, 'die Vorbestellung 4711')
        ->and(fn () => app(IssueAdmissionClaimLink::class)->handle($ticket, 'friend@example.test'))
        ->toThrow(AdmissionLockedException::class, 'die Vorbestellung 4711');

    expect($ticket->fresh()->holder_user_id)->toBeNull()
        ->and($link->fresh()->claimed_at)->toBeNull()
        ->and(AdmissionClaimLink::withoutBrandScope()->where('admission_id', $ticket->id)->count())->toBe(1);
});

it('names every lock, oldest first', function (): void {
    $this->withBrand();
    $buyer = User::factory()->create();
    $ticket = lockTestHeldTicket($buyer->id);
    AdmissionLock::factory()->forAdmission($ticket)->create(['label' => 'die Vorbestellung 4711', 'created_at' => now()->subHour()]);
    AdmissionLock::factory()->forAdmission($ticket)->create(['label' => 'die Anmeldung zu „Mario Kart“', 'created_at' => now()]);

    try {
        app(UnassignHolder::class)->handle($ticket, UnassignHolder::ACTOR_MANAGER, $buyer->id, UnassignHolder::REASON_MANAGER);
        $this->fail('The holder change was not refused.');
    } catch (AdmissionLockedException $exception) {
        expect($exception->labels)->toBe(['die Vorbestellung 4711', 'die Anmeldung zu „Mario Kart“']);
    }
});

it('answers the manager\'s take-back and invite with a form error naming the lock', function (): void {
    $this->withBrand();
    $buyer = User::factory()->create();
    $held = lockTestHeldTicket($buyer->id);
    event(lockTestRequest($held));
    $open = Admission::factory()->forRegistration($held->registration_id)->create(['holder_user_id' => null, 'buyer_user_id' => $buyer->id]);
    AdmissionLock::factory()->forAdmission($open)->create(['label' => 'die Vorbestellung 4711']);

    $this->actingAs($buyer)
        ->from('/my/registrations/'.$held->registration_id)
        ->delete('/my/admissions/'.$held->id.'/holder')
        ->assertRedirect('/my/registrations/'.$held->registration_id)
        ->assertSessionHasErrors(['holder' => 'This ticket is locked by die Anmeldung zu „CS2 5on5“, so its holder cannot change.']);

    $this->actingAs($buyer)
        ->from('/my/registrations/'.$held->registration_id)
        ->post('/my/admissions/'.$open->id.'/holder')
        ->assertSessionHasErrors(['holder' => 'This ticket is locked by die Vorbestellung 4711, so its holder cannot change.']);

    $this->actingAs($buyer)
        ->from('/my/registrations/'.$held->registration_id)
        ->post('/my/admissions/'.$open->id.'/invite', ['email' => 'friend@example.test'])
        ->assertSessionHasErrors(['email' => 'This ticket is locked by die Vorbestellung 4711, so its holder cannot change.']);

    expect($held->fresh()->holder_user_id)->not->toBeNull()
        ->and($open->fresh()->holder_user_id)->toBeNull()
        ->and(AdmissionClaimLink::withoutBrandScope()->where('admission_id', $open->id)->exists())->toBeFalse();
});

it('answers a claim on a locked ticket with the claim route\'s usual 410', function (): void {
    $this->withBrand();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->create(['holder_user_id' => null]);
    $link = app(IssueAdmissionClaimLink::class)->handle($ticket);
    AdmissionLock::factory()->forAdmission($ticket)->create();

    $this->actingAs(User::factory()->create())
        ->post(app(ClaimLinkUrl::class)->urlFor($link))
        ->assertStatus(410);

    expect($ticket->fresh()->holder_user_id)->toBeNull();
});

it('releases the locks of a cancelled registration instead of refusing it, and keeps a checked-in ticket\'s', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $ticket = Admission::factory()->forRegistration($registrationId)->assigned()->create();
    $attended = Admission::factory()->forRegistration($registrationId)->assigned()->create();
    CheckIn::factory()->create(['admission_id' => $attended->id, 'registration_id' => $registrationId]);
    event(lockTestRequest($ticket));
    event(lockTestRequest($attended));
    Event::fake([AdmissionUnlocked::class]);

    event(new RegistrationCancelled(
        registrationId: $registrationId,
        cancelledByUserId: null,
        reasonCode: 'registrant-request',
        cancelledAt: now()->toIso8601String(),
    ));

    expect($ticket->fresh()->state)->toBe(AdmissionState::Revoked)
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->exists())->toBeFalse()
        // Attendance happened: the admission stands, and so does its lock.
        ->and($attended->fresh()->state)->toBe(AdmissionState::Assigned)
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $attended->id)->exists())->toBeTrue();

    Event::assertDispatchedTimes(AdmissionUnlocked::class, 1);
    Event::assertDispatched(AdmissionUnlocked::class, fn (AdmissionUnlocked $e): bool => $e->admissionId === $ticket->id
        && $e->reason === 'revoked'
        && $e->revocationReasonCode === 'registration_cancelled'
        && $e->holderUserId === $ticket->holder_user_id
        && $e->originModule === 'competition');
});

it('releases the lock of a unit a quantity reduction takes', function (): void {
    $this->withBrand();
    $registrationId = (string) Str::ulid();
    $unit = Admission::factory()->forRegistration($registrationId)->create(['holder_user_id' => null]);
    AdmissionLock::factory()->forAdmission($unit)->create();
    Event::fake([AdmissionUnlocked::class]);

    event(new RegistrationQuantityReduced(
        registrationId: $registrationId,
        reductionId: (string) Str::ulid(),
        registrationTypeId: (string) Str::ulid(),
        eventId: $unit->event_id,
        brandId: $unit->brand_id,
        registrantUserId: (string) Str::ulid(),
        removedUnits: 1,
        previousQuantity: 2,
        newQuantity: 1,
        removedGrants: [['kind' => 'admission', 'role' => 'visitor', 'quantity' => 1, 'resource_type_id' => null, 'resource_type_ids' => null, 'seating_mode' => null]],
        reasonCode: 'registrant-request',
        reducedByUserId: null,
        reducedAt: now()->toIso8601String(),
    ));

    expect($unit->fresh()->state)->toBe(AdmissionState::Revoked)
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $unit->id)->exists())->toBeFalse();
    Event::assertDispatched(AdmissionUnlocked::class, fn (AdmissionUnlocked $e): bool => $e->reason === 'revoked'
        && $e->revocationReasonCode === 'registration_quantity_reduced');
});

it('releases the lock of a crew badge whose shift assignment was released', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $userId = (string) Str::ulid();
    $badge = app(IssueCrewAdmission::class)->handle('asg-locked', $eventId, $brand->getKey(), $userId, 'crew');
    event(lockTestRequest($badge));
    Event::fake([AdmissionUnlocked::class]);

    event(new AssignmentReleased('asg-locked', 'shift-1', $eventId, $brand->getKey(), $userId, 'released', now()->toIso8601String()));

    expect($badge->fresh()->state)->toBe(AdmissionState::Revoked)
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $badge->id)->exists())->toBeFalse();
    Event::assertDispatched(AdmissionUnlocked::class, fn (AdmissionUnlocked $e): bool => $e->admissionId === $badge->id
        && $e->reason === 'revoked'
        && $e->revocationReasonCode === 'assignment_released'
        && $e->holderUserId === $userId);
});

it('releases the lock when the order behind the ticket is refunded', function (): void {
    $brand = $this->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();
    app(RotateEntranceSigningKey::class)->handle($brand->id);

    $quota = Quota::factory()->withCapacity(5)->create();
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced()
        ->create();
    $type->quotas()->attach($quota);
    $registration = app(SubmitRegistration::class)->handle(
        $type,
        (string) Str::ulid(),
        new SubmitRegistrationData(organizationName: null, billingRecipientName: null, billingEmail: null),
    );
    event(new OrderPaid(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        amountPaid: '35.70',
        currency: 'EUR',
        paidAt: now()->toIso8601String(),
        settlementMethod: 'manual',
    ));
    /** @var Admission $ticket */
    $ticket = Admission::query()->where('registration_id', $registration->id)->firstOrFail();
    $ticket->forceFill(['holder_user_id' => (string) Str::ulid(), 'state' => AdmissionState::Assigned])->save();
    event(lockTestRequest($ticket));
    Event::fake([AdmissionUnlocked::class]);

    event(new OrderRefunded(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        amountRefunded: '35.70',
        currency: 'EUR',
        creditNoteId: (string) Str::ulid(),
        reasonCode: 'goodwill',
        refundedAt: now()->toIso8601String(),
        whole: true,
    ));

    expect($ticket->fresh()->state)->toBe(AdmissionState::Revoked)
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->exists())->toBeFalse();
    Event::assertDispatched(AdmissionUnlocked::class, fn (AdmissionUnlocked $e): bool => $e->admissionId === $ticket->id
        && $e->reason === 'revoked'
        && $e->revocationReasonCode === 'registration_cancelled');
});
