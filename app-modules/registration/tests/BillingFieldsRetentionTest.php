<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Registration\Listeners\PruneBillingFields;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * #699: billing details on registrations and waiting-list entries are cleared
 * on the event's clock, and only for that event. Nothing changes until a rule
 * exists, because only the sweep emits the signal.
 */
function billingRetentionSignal(string $eventId, string $category = PruneBillingFields::CATEGORY, ?string $signalEventId = 'same'): RetentionPeriodElapsed
{
    return new RetentionPeriodElapsed(
        ruleId: (string) Str::ulid(),
        brandId: null,
        dataCategory: $category,
        cutoffAt: now()->toIso8601String(),
        eventId: $signalEventId === 'same' ? $eventId : $signalEventId,
    );
}

it('clears the billing columns of that event and keeps the registration', function (): void {
    $this->withBrand();

    $registration = Registration::factory()->withBillingParty('DE123456789')->create();
    $other = Registration::factory()->withBillingParty()->create();
    $waiting = WaitlistEntry::factory()->create([
        'event_id' => $registration->event_id,
        'billing_recipient_name' => 'Waiting Person',
        'billing_email' => 'wait@example.test',
        'billing_vat_id' => 'DE1',
    ]);

    app(PruneBillingFields::class)->handle(billingRetentionSignal($registration->event_id));

    $registration->refresh();
    expect($registration->billing_recipient_name)->toBeNull()
        ->and($registration->billing_email)->toBeNull()
        ->and($registration->billing_address_line)->toBeNull()
        ->and($registration->billing_postal_code)->toBeNull()
        ->and($registration->billing_city)->toBeNull()
        ->and($registration->billing_country_code)->toBeNull()
        ->and($registration->billing_vat_id)->toBeNull()
        // The registration itself, its type and its registrant stay.
        ->and($registration->exists)->toBeTrue()
        ->and($registration->registrant_user_id)->not->toBeNull()
        ->and($registration->organization_name)->not->toBeNull();

    expect($waiting->refresh()->billing_recipient_name)->toBeNull()
        ->and($waiting->billing_email)->toBeNull();

    // Another event's registration is untouched (the refusal half).
    expect($other->refresh()->billing_recipient_name)->not->toBeNull()
        ->and($other->billing_email)->not->toBeNull();
});

it('ignores a signal without an event, and another category', function (): void {
    $this->withBrand();

    $registration = Registration::factory()->withBillingParty()->create();

    app(PruneBillingFields::class)->handle(billingRetentionSignal($registration->event_id, signalEventId: null));
    app(PruneBillingFields::class)->handle(billingRetentionSignal($registration->event_id, 'messaging.delivery-log'));

    expect($registration->refresh()->billing_recipient_name)->not->toBeNull();
    expect(app(PruneBillingFields::class)->countFor(billingRetentionSignal($registration->event_id, signalEventId: null)))->toBe([]);
});

it('counts per brand without reading anyone out and changes nothing', function (): void {
    $brand = $this->withBrand();

    $registration = Registration::factory()->withBillingParty()->create();
    Registration::factory()->create(['event_id' => $registration->event_id]); // holds nothing

    $counts = app(PruneBillingFields::class)->countFor(billingRetentionSignal($registration->event_id));

    expect($counts)->toBe([$brand->getKey() => 1])
        ->and($registration->refresh()->billing_email)->not->toBeNull();
});

it('is registered with the retention categories on the event clock', function (): void {
    $registry = app(RetentionCategoryRegistry::class);

    expect($registry->has(PruneBillingFields::CATEGORY))->toBeTrue()
        ->and($registry->counterOf(PruneBillingFields::CATEGORY))->toBe(PruneBillingFields::class)
        ->and($registry->proposedMonthsOf(PruneBillingFields::CATEGORY))->toBe(12);
});

it('runs the clearing a second time without harm', function (): void {
    $this->withBrand();

    $registration = Registration::factory()->withBillingParty()->create();

    app(PruneBillingFields::class)->handle(billingRetentionSignal($registration->event_id));
    app(PruneBillingFields::class)->handle(billingRetentionSignal($registration->event_id));

    expect(app(PruneBillingFields::class)->countFor(billingRetentionSignal($registration->event_id)))->toBe([]);
});
