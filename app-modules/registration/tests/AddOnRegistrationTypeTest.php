<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Audience\TicketHolding;
use Konventix\Platform\Audience\TicketHoldingContributor;
use Konventix\Registration\Actions\CancelPendingRegistrationForCart;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\MyRegistrationData;
use Konventix\Registration\Data\PublicOfferData;
use Konventix\Registration\Enums\CartHoldEnded;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * #821 (SX31): "+1 Tisch" felt like buying one more ticket. An add-on type is
 * an extra to the registrant's own place at the event: it is refused without
 * one (a ticket in their name, or an own ordinary registration that is
 * confirmed, approved or still held in the cart), it grants no ticket itself,
 * and the shop and "my registrations" say it is an extra.
 *
 * Helpers prefixed `addOn` (process-global, `.ai/rules/tests.md`).
 */
function addOnTypes(): array
{
    $eventId = (string) Str::ulid();
    $make = fn (bool $addOn, string $name) => RegistrationType::factory()
        ->confirmationGate(ConfirmationGate::OnSubmit)
        ->settlement(RegistrationSettlement::Free)
        ->create(['event_id' => $eventId, 'name' => $name, 'is_addon' => $addOn]);

    return ['ticket' => $make(false, 'Standard'), 'table' => $make(true, '+1 Tisch'), 'eventId' => $eventId];
}

function addOnSubmit(RegistrationType $type, string $userId): Registration
{
    return app(SubmitRegistration::class)->handle($type, $userId, emptySubmission());
}

it('refuses an add-on to somebody without an own place at the event, and creates nothing', function (): void {
    $this->withBrand();
    ['table' => $table] = addOnTypes();
    $userId = (string) Str::ulid();

    expect(fn () => addOnSubmit($table, $userId))->toThrow(ValidationException::class);
    expect(Registration::query()->where('registrant_user_id', $userId)->exists())->toBeFalse();
});

it('takes an add-on from somebody with an own confirmed registration of the event', function (): void {
    $this->withBrand();
    ['ticket' => $ticket, 'table' => $table] = addOnTypes();
    $userId = (string) Str::ulid();
    addOnSubmit($ticket, $userId);

    expect(addOnSubmit($table, $userId)->status)->toBe(RegistrationStatus::Confirmed);
});

it('takes an add-on bought with the ticket in one cart, but not once that cart hold has run out', function (): void {
    $this->withBrand();
    ['ticket' => $ticket, 'table' => $table] = addOnTypes();
    $userId = (string) Str::ulid();
    $base = Registration::factory()->create([
        'registration_type_id' => $ticket->id, 'event_id' => $ticket->event_id, 'registrant_user_id' => $userId,
        'status' => RegistrationStatus::Submitted, 'cart_hold_expires_at' => now()->addMinutes(10),
    ]);

    expect(addOnSubmit($table, $userId)->registration_type_id)->toBe($table->id);

    $base->forceFill(['cart_hold_expires_at' => now()->subMinute()])->save();

    expect(fn () => addOnSubmit($table, $userId))->toThrow(ValidationException::class);
});

it('counts neither another event\'s registration nor another add-on as the place an add-on needs', function (): void {
    $this->withBrand();
    ['table' => $table] = addOnTypes();
    ['ticket' => $elsewhere] = addOnTypes();
    $userId = (string) Str::ulid();
    addOnSubmit($elsewhere, $userId);
    Registration::factory()->create([
        'registration_type_id' => $table->id, 'event_id' => $table->event_id, 'registrant_user_id' => $userId,
        'status' => RegistrationStatus::Confirmed,
    ]);

    expect(fn () => addOnSubmit($table, $userId))->toThrow(ValidationException::class);
});

it('takes an add-on from somebody who holds a ticket somebody else bought them', function (): void {
    $this->withBrand();
    ['table' => $table, 'eventId' => $eventId] = addOnTypes();
    $userId = (string) Str::ulid();
    app()->instance(TicketHolding::class, new TicketHolding([new class($userId, $eventId) implements TicketHoldingContributor
    {
        public function __construct(private readonly string $userId, private readonly string $eventId) {}

        public function admissionIdFor(string $userId, string $eventId): ?string
        {
            return $userId === $this->userId && $eventId === $this->eventId ? (string) Str::ulid() : null;
        }
    }]));

    expect(addOnSubmit($table, $userId)->registration_type_id)->toBe($table->id);
});

it('tells the shop and "my registrations" which offer is an extra', function (): void {
    $this->withBrand();
    ['ticket' => $ticket, 'table' => $table] = addOnTypes();
    $userId = (string) Str::ulid();
    addOnSubmit($ticket, $userId);
    $extra = addOnSubmit($table, $userId)->load('registrationType');

    expect(PublicOfferData::ofType($table)->isAddOn)->toBeTrue()
        ->and(PublicOfferData::ofType($ticket)->isAddOn)->toBeFalse()
        ->and(MyRegistrationData::ofRegistrations([$extra])[0]->isAddOn)->toBeTrue();
});

/**
 * #821, the cart: a ticket and its table bought together, both waiting in the cart.
 *
 * @return array{ticket: Registration, table: Registration}
 */
function addOnCart(RegistrationType $ticketType, RegistrationType $tableType, string $userId): array
{
    $pending = fn (RegistrationType $type) => Registration::factory()->create([
        'registration_type_id' => $type->id, 'event_id' => $type->event_id, 'registrant_user_id' => $userId,
        'status' => RegistrationStatus::Submitted, 'payment_status' => PaymentStatus::Pending,
        'cart_hold_expires_at' => now()->addMinutes(10),
    ]);

    return ['ticket' => $pending($ticketType), 'table' => $pending($tableType)];
}

it('takes the unpaid table out of the cart with the ticket it was bought with', function (CartHoldEnded $how): void {
    $brand = $this->withBrand();
    ['ticket' => $ticketType, 'table' => $tableType] = addOnTypes();
    $userId = (string) Str::ulid();
    ['ticket' => $ticket, 'table' => $table] = addOnCart($ticketType, $tableType, $userId);

    app(CancelPendingRegistrationForCart::class)->handle((string) $brand->getKey(), (string) $ticket->id, $how);

    expect($ticket->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($table->fresh()->status)->toBe(RegistrationStatus::Cancelled);
})->with([CartHoldEnded::Removed, CartHoldEnded::Expired]);

it('keeps the table when the person still has a place at the event, and never touches a paid one', function (): void {
    $brand = $this->withBrand();
    ['ticket' => $ticketType, 'table' => $tableType] = addOnTypes();
    $userId = (string) Str::ulid();
    ['ticket' => $ticket, 'table' => $table] = addOnCart($ticketType, $tableType, $userId);
    // A second, confirmed ticket of the same person.
    addOnSubmit($ticketType, $userId);

    app(CancelPendingRegistrationForCart::class)->handle((string) $brand->getKey(), (string) $ticket->id, CartHoldEnded::Removed);

    expect($table->fresh()->status)->toBe(RegistrationStatus::Submitted);

    // Without any other place, a paid table still stays: that is the operator's call, not the cart's.
    $otherUser = (string) Str::ulid();
    ['ticket' => $lonely, 'table' => $paid] = addOnCart($ticketType, $tableType, $otherUser);
    $paid->forceFill(['status' => RegistrationStatus::Confirmed, 'payment_status' => PaymentStatus::Paid])->save();

    app(CancelPendingRegistrationForCart::class)->handle((string) $brand->getKey(), (string) $lonely->id, CartHoldEnded::Removed);

    expect($paid->fresh()->status)->toBe(RegistrationStatus::Confirmed);
});
