<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus as CommercePaymentStatus;
use Konventix\Commerce\Models\CheckedInAdmission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus as RegistrationPaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * `konventix:reconcile` (#172): a clean world reports nothing, and each kind of
 * drift is found by a fixture that creates exactly that drift. The command is
 * read-only; the last test proves it by counting writes.
 */
function reconcile(array $options = []): array
{
    $exit = Artisan::call('konventix:reconcile', array_merge(['--grace' => 0, '--json' => true], $options));
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    return ['exit' => $exit] + $report + ['by' => collect($report['checks'])->keyBy('check')->all()];
}

/** @return array{registration: Registration, admission: Admission} */
function reconcilableTicket(RegistrationSettlement $settlement, ConfirmationGate $gate, bool $admits = true): array
{
    $type = RegistrationType::factory()->settlement($settlement)->confirmationGate($gate)->withGrants($admits
        ? [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)]
        : [new GrantData(kind: GrantKind::Seating, role: 'visitor', quantity: 1)])->create();
    $registration = Registration::factory()->forType($type)->confirmed()->create();
    $admission = $admits
        ? Admission::factory()->forRegistration($registration->id)->create(['event_id' => $registration->event_id])
        : null;

    return ['registration' => $registration, 'admission' => $admission];
}

/**
 * A world in which every module agrees, including the states that look like
 * drift but are not: abandoned and superseded checkouts, a payment that was
 * reversed, an invoice type that admits before it is paid, free and external
 * types without an order, a type that grants no admission, a crew badge.
 */
function cleanWorld(): void
{
    // Paid on payment, with an abandoned sibling order and a superseded payment.
    $paid = reconcilableTicket(RegistrationSettlement::Instant, ConfirmationGate::OnPayment);
    $paid['registration']->forceFill(['payment_status' => RegistrationPaymentStatus::Paid])->save();
    $order = Order::factory()->settles('registration', $paid['registration']->id)->paid()->create();
    Order::factory()->settles('registration', $paid['registration']->id)->forRequest((string) Str::ulid())
        ->create(['status' => OrderStatus::Abandoned, 'abandoned_at' => now()]);
    Payment::factory()->create(['order_id' => $order->id, 'status' => CommercePaymentStatus::Superseded]);
    Payment::factory()->create(['order_id' => $order->id, 'status' => CommercePaymentStatus::Succeeded]);

    // Checked in on both sides.
    $checkIn = CheckIn::factory()->create(['admission_id' => $paid['admission']->id, 'registration_id' => $paid['registration']->id]);
    (new CheckedInAdmission(['admission_id' => $paid['admission']->id, 'registration_id' => $paid['registration']->id, 'first_checked_in_at' => $checkIn->scanned_at]))
        ->forceFill(['brand_id' => $paid['admission']->brand_id])->save();

    // Money left again: the confirmation stays by design (ADR-0057 point 5).
    $reversed = reconcilableTicket(RegistrationSettlement::Instant, ConfirmationGate::OnPayment);
    Order::factory()->settles('registration', $reversed['registration']->id)->create(['status' => OrderStatus::PaymentReversed, 'paid_at' => now()]);

    // Invoice type admitting on submit: pending order, live admission.
    $invoice = reconcilableTicket(RegistrationSettlement::Invoice, ConfirmationGate::OnSubmit);
    Order::factory()->settles('registration', $invoice['registration']->id)->create();

    // Free and external: no order exists by definition.
    reconcilableTicket(RegistrationSettlement::Free, ConfirmationGate::OnSubmit);
    reconcilableTicket(RegistrationSettlement::External, ConfirmationGate::OnPayment);

    // Confirmed, but the type grants no admission: nothing to issue.
    reconcilableTicket(RegistrationSettlement::Free, ConfirmationGate::OnSubmit, admits: false);

    // A crew badge has no registration at all.
    Admission::factory()->create(['registration_id' => null, 'assignment_id' => (string) Str::ulid(), 'role' => 'crew']);
}

it('reports nothing on a world where the modules agree', function (): void {
    $this->withBrand();
    cleanWorld();

    $report = reconcile();

    expect($report['exit'])->toBe(0)
        ->and($report['drift'])->toBe(0)
        ->and(collect($report['checks'])->pluck('skipped')->unique()->all())->toBe([false])
        ->and(collect($report['checks'])->pluck('count')->sum())->toBe(0)
        ->and($report['checks'])->toHaveCount(4);
});

it('finds a paid order whose registration is not confirmed, and one whose registration is gone', function (): void {
    $this->withBrand();
    cleanWorld();
    $notConfirmed = Registration::factory()->approved()->create();
    $orderA = Order::factory()->settles('registration', $notConfirmed->id)->paid()->create();
    $orderB = Order::factory()->paid()->create(); // settles a registration that does not exist

    $report = reconcile();
    $check = $report['by']['paid-order-without-confirmed-registration'];

    expect($report['exit'])->toBe(1)
        ->and($check['count'])->toBe(2)
        ->and(collect($check['findings'])->pluck('subject_id')->sort()->values()->all())->toBe(collect([$orderA->id, $orderB->id])->sort()->values()->all())
        ->and($report['drift'])->toBe(2);
});

it('finds a confirmed registration whose admissions were never issued', function (): void {
    $this->withBrand();
    cleanWorld();
    $lost = reconcilableTicket(RegistrationSettlement::Free, ConfirmationGate::OnSubmit);
    $lost['admission']->delete();

    $report = reconcile();

    expect($report['exit'])->toBe(1)
        ->and($report['by']['confirmed-registration-without-admission']['count'])->toBe(1)
        ->and($report['by']['confirmed-registration-without-admission']['findings'][0]['subject_id'])->toBe($lost['registration']->id)
        ->and($report['drift'])->toBe(1);
});

it('does not call a registration drift whose admissions were all revoked', function (): void {
    $this->withBrand();
    cleanWorld();
    $reduced = reconcilableTicket(RegistrationSettlement::Free, ConfirmationGate::OnSubmit);
    $reduced['admission']->forceFill(['state' => AdmissionState::Revoked])->save();

    expect(reconcile()['drift'])->toBe(0);
});

it('finds a live admission with no paid order behind it, whatever else the registration has', function (): void {
    $this->withBrand();
    cleanWorld();
    $unpaid = reconcilableTicket(RegistrationSettlement::Instant, ConfirmationGate::OnPayment);
    // Only an abandoned order and a pending one: neither backs a ticket.
    Order::factory()->settles('registration', $unpaid['registration']->id)->forRequest((string) Str::ulid())->create(['status' => OrderStatus::Abandoned, 'abandoned_at' => now()]);
    Order::factory()->settles('registration', $unpaid['registration']->id)->create();
    $refunded = reconcilableTicket(RegistrationSettlement::Instant, ConfirmationGate::OnPayment);
    Order::factory()->settles('registration', $refunded['registration']->id)->create(['status' => OrderStatus::Refunded]);
    $none = reconcilableTicket(RegistrationSettlement::Instant, ConfirmationGate::OnPayment);

    $report = reconcile();
    $check = $report['by']['admission-without-paid-order'];

    expect($report['exit'])->toBe(1)
        ->and($check['count'])->toBe(3)
        ->and(collect($check['findings'])->pluck('subject_id')->sort()->values()->all())
        ->toBe(collect([$unpaid['admission']->id, $refunded['admission']->id, $none['admission']->id])->sort()->values()->all())
        ->and($report['drift'])->toBe(3);
});

it('ignores a revoked admission without a paid order', function (): void {
    $this->withBrand();
    cleanWorld();
    $cancelled = reconcilableTicket(RegistrationSettlement::Instant, ConfirmationGate::OnPayment);
    $cancelled['admission']->forceFill(['state' => AdmissionState::Revoked])->save();

    expect(reconcile()['drift'])->toBe(0);
});

it('finds Commerce recording a check-in that Admission does not hold', function (): void {
    $brand = $this->withBrand();
    cleanWorld();
    $ticket = reconcilableTicket(RegistrationSettlement::Free, ConfirmationGate::OnSubmit);
    (new CheckedInAdmission(['admission_id' => $ticket['admission']->id, 'registration_id' => $ticket['registration']->id, 'first_checked_in_at' => now()]))
        ->forceFill(['brand_id' => $brand->getKey()])->save();
    // A second one: the check-in exists but was cancelled.
    $cancelled = reconcilableTicket(RegistrationSettlement::Free, ConfirmationGate::OnSubmit);
    CheckIn::factory()->create(['admission_id' => $cancelled['admission']->id, 'registration_id' => $cancelled['registration']->id, 'cancelled_at' => now()]);
    (new CheckedInAdmission(['admission_id' => $cancelled['admission']->id, 'registration_id' => $cancelled['registration']->id, 'first_checked_in_at' => now()]))
        ->forceFill(['brand_id' => $brand->getKey()])->save();

    $report = reconcile();
    $check = $report['by']['check-in-read-model-contradicts-admission'];

    expect($report['exit'])->toBe(1)
        ->and($check['count'])->toBe(2)
        ->and(collect($check['findings'])->pluck('subject_id')->sort()->values()->all())
        ->toBe(collect([$ticket['admission']->id, $cancelled['admission']->id])->sort()->values()->all());
});

it('finds Admission holding a check-in that Commerce does not know', function (): void {
    $this->withBrand();
    cleanWorld();
    $ticket = reconcilableTicket(RegistrationSettlement::Free, ConfirmationGate::OnSubmit);
    CheckIn::factory()->create(['admission_id' => $ticket['admission']->id, 'registration_id' => $ticket['registration']->id]);

    $report = reconcile();
    $check = $report['by']['check-in-read-model-contradicts-admission'];

    expect($report['exit'])->toBe(1)
        ->and($check['count'])->toBe(1)
        ->and($check['findings'][0]['subject_id'])->toBe($ticket['admission']->id)
        ->and($check['findings'][0]['detail'])->toContain('Commerce does not record it');
});

it('skips rows younger than the grace period, since their listeners may still be running', function (): void {
    $this->withBrand();
    Order::factory()->settles('registration', Registration::factory()->approved()->create()->id)->paid()->create();

    expect(reconcile(['--grace' => 15])['drift'])->toBe(0)
        ->and(reconcile(['--grace' => 0])['drift'])->toBe(1);
});

it('pages in small chunks and still counts every drifted row, printing at most --limit', function (): void {
    $this->withBrand();
    foreach (range(1, 5) as $ignored) {
        Order::factory()->paid()->create();
    }

    $report = reconcile(['--chunk' => 2, '--limit' => 3]);
    $check = $report['by']['paid-order-without-confirmed-registration'];

    expect($check['count'])->toBe(5)->and($check['findings'])->toHaveCount(3);
});

it('narrows to one check and to one brand', function (): void {
    $brand = $this->withBrand();
    Order::factory()->paid()->create();

    expect(reconcile(['--only' => ['admission-without-paid-order']])['drift'])->toBe(0)
        ->and(reconcile(['--brand' => $brand->getKey()])['drift'])->toBe(1)
        ->and(reconcile(['--brand' => (string) Str::ulid()])['drift'])->toBe(0);
});

it('writes nothing: no insert, update or delete is issued, even with drift', function (): void {
    $this->withBrand();
    cleanWorld();
    Order::factory()->paid()->create();
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete|truncate|alter|create|drop|lock)\b/i', $query->sql) === 1 || str_contains(strtolower($query->sql), 'for update')) {
            $writes[] = $query->sql;
        }
    });

    $report = reconcile();
    Artisan::call('konventix:reconcile', ['--grace' => 0]);

    expect($report['exit'])->toBe(1)->and($writes)->toBe([]);
});

it('prints a readable report and fails the exit code on drift', function (): void {
    $this->withBrand();
    Order::factory()->paid()->create();

    $this->artisan('konventix:reconcile', ['--grace' => 0])
        ->expectsOutputToContain('[DRIFT]')
        ->expectsOutputToContain('Nothing was changed.')
        ->assertExitCode(1);
});
