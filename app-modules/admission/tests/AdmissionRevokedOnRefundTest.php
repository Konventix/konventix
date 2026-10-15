<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Actions\RotateEntranceSigningKey;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Commerce\Events\OrderLineCancelled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Commerce\Events\PaymentReversed;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * #24: a refund or storno reaches the door. Commerce's event cancels the
 * registration (Registration listener), `RegistrationCancelled` revokes the
 * admissions (Admission listener), and the revocation travels to every door
 * as a `KIND_REVOKED` entry in the entrance delta feed (ADR-0033). That is
 * why tickets are never rotated on cancellation (`TicketTokenIssued` is not
 * planned): the token stays the same, the door learns it is revoked.
 *
 * Real event dispatch end to end, no fakes: the chain is the thing under
 * test. `PaymentReversed` is the deliberate counter-case (ADR-0005, ADR-0057
 * point 6): money moving back does not cancel the admission, only the
 * repayment deadline (`OrderCancelled`) or a refund does.
 *
 * Helper names prefixed `refundRevoke*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */

/**
 * A confirmed, paid registration with its admissions issued by the real
 * `RegistrationConfirmed` listener.
 *
 * @return array{0: Registration, 1: list<Admission>}
 */
function refundRevokePaidRegistration(): array
{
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

    $registration->refresh();

    return [$registration, Admission::query()->where('registration_id', $registration->id)->get()->all()];
}

function refundRevokeAssertRevokedAtTheDoor(Registration $registration, array $admissions): void
{
    $registration->refresh();

    expect($admissions)->not->toBeEmpty()
        ->and($registration->status)->toBe(RegistrationStatus::Cancelled);

    foreach ($admissions as $admission) {
        expect($admission->refresh()->state)->toBe(AdmissionState::Revoked);
    }

    $entries = EntranceDeltaEntry::query()
        ->where('kind', EntranceDeltaEntry::KIND_REVOKED)
        ->whereIn('admission_id', array_map(static fn (Admission $a): string => $a->id, $admissions))
        ->get();

    // Exactly one revoked entry per admission.
    expect($entries)->toHaveCount(count($admissions));

    $lane = entranceTestLane($registration->event_id);

    $served = collect(test()->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))
        ->assertOk()
        ->json('entries'))
        ->where('kind', 'revoked')
        ->pluck('admission_id')
        ->sort()
        ->values()
        ->all();

    expect($served)->toBe(collect($admissions)->pluck('id')->sort()->values()->all());
}

beforeEach(function (): void {
    $brand = $this->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();
    app(RotateEntranceSigningKey::class)->handle($brand->id);
});

it('revokes the admissions and feeds the door when the order is refunded', function (): void {
    [$registration, $admissions] = refundRevokePaidRegistration();

    expect($admissions)->not->toBeEmpty();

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

    refundRevokeAssertRevokedAtTheDoor($registration, $admissions);
});

it('revokes the admissions and feeds the door when the registration line of a cart order is cancelled', function (): void {
    [$registration, $admissions] = refundRevokePaidRegistration();

    event(new OrderLineCancelled(
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        kind: 'registration',
        refId: $registration->id,
        orderRequestKey: (string) Str::ulid(),
        reasonCode: 'order_refunded',
        cancelledByUserId: null,
        cancelledAt: now()->toIso8601String(),
    ));

    refundRevokeAssertRevokedAtTheDoor($registration, $admissions);
});

it('keeps the admissions valid and the door feed silent when a payment is only reversed', function (): void {
    [$registration, $admissions] = refundRevokePaidRegistration();

    expect($admissions)->not->toBeEmpty();

    event(new PaymentReversed(
        reversalId: (string) Str::ulid(),
        paymentId: (string) Str::ulid(),
        orderId: (string) Str::ulid(),
        brandId: $registration->brand_id,
        settlesType: 'registration',
        settlesId: $registration->id,
        kind: 'return',
        amount: '35.70',
        currency: 'EUR',
        settlementMethod: 'stripe',
        settlementAccountId: null,
        providerReference: 'dp_'.Str::random(12),
        reasonCode: 'insufficient_funds',
        repayDueOn: now()->addDays(7)->toDateString(),
        reversedAt: now()->toIso8601String(),
    ));

    // ADR-0005 / ADR-0057 point 6: until the repayment deadline the person
    // keeps the ticket, and the door is told nothing.
    expect($registration->refresh()->status)->toBe(RegistrationStatus::Confirmed);

    foreach ($admissions as $admission) {
        expect($admission->refresh()->state)->toBe(AdmissionState::Issued);
    }

    expect(EntranceDeltaEntry::query()->where('kind', EntranceDeltaEntry::KIND_REVOKED)->count())->toBe(0);

    $lane = entranceTestLane($registration->event_id);

    expect(collect($this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))
        ->assertOk()
        ->json('entries'))->where('kind', 'revoked')->all())->toBe([]);
});
