<?php

declare(strict_types=1);

use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Models\MediaItem;
use Konventix\Registration\Actions\ApproveRegistration;
use Konventix\Registration\Actions\CancelPendingRegistrationForCart;
use Konventix\Registration\Actions\CancelRegistration;
use Konventix\Registration\Actions\RecordOrderPaidForRegistration;
use Konventix\Registration\Actions\RejectRegistration;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Data\RegistrationMailData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\CartHoldEnded;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationSettlementRequested;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\Data;

/**
 * ADR-0048 point 3: Registration owns its own lifecycle mail — a registration
 * tells its holder every time its state changes. `RegistrationSettlementRequested`
 * is faked throughout wherever a type would otherwise trigger it (`instant`/
 * `on_payment`, exhibitor `invoice`/`on_approval`): Commerce's own listener
 * on that event needs a seller identity this file has no reason to set up,
 * and none of these tests are about settlement (`SettlementRequestTest.php`
 * already covers that faking pattern for the same reason).
 */
/**
 * The `registration.confirmed` payload as it looked before the cart fields
 * existed — what a message already on Messaging's queue, or replayed from
 * the delivery log, still carries.
 */
final class RegistrationMailsLegacyConfirmedPayload extends Data
{
    public function __construct(
        public readonly string $registrationTypeName,
        public readonly string $registrationUrl,
        public readonly ?string $eventName = null,
        public readonly ?string $holderName = null,
    ) {}
}

function regMailsRecipient(string $brandId): User
{
    $user = User::factory()->create();

    // Messaging's recipient read model has no factory of its own — rows
    // exist only through `ProjectRecipient`'s projection, so a test that
    // needs `SendMessage` to resolve an address emits the Identity event
    // instead (mirrors `Konventix\Commerce\Tests\orderMailsRecipient`).
    event(new UserRegistered(
        userId: $user->id,
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    return $user;
}

function regMailsFreeSubmission(): SubmitRegistrationData
{
    return new SubmitRegistrationData(organizationName: null, billingRecipientName: 'Ada Lovelace', billingEmail: 'ada@example.test');
}

function regMailsBilledSubmission(): SubmitRegistrationData
{
    return new SubmitRegistrationData(
        organizationName: 'Musterfirma GmbH',
        billingRecipientName: 'Erika Musterfrau',
        billingEmail: 'rechnung@musterfirma.example',
        billingAddressLine: 'Musterstraße 1',
        billingPostalCode: '18439',
        billingCity: 'Stralsund',
        billingCountryCode: 'DE',
    );
}

function regMailsInstantOnPaymentType(): RegistrationType
{
    return RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnPayment)
        ->priced(unitAmountNet: '30.00')
        ->create();
}

function regMailsInvoiceNoApprovalType(): RegistrationType
{
    return RegistrationType::factory()
        ->settlement(RegistrationSettlement::Invoice)
        ->confirmationGate(ConfirmationGate::OnSubmit)
        ->priced(unitAmountNet: '250.00')
        ->create();
}

/**
 * Asserts the push landed on Messaging's own `messaging` queue — the
 * documented convention (`SendQueuedMessage` never dispatches with
 * `->onQueue(...)` elsewhere, see its own docblock) — before handing back
 * the matching jobs for the caller's own payload assertions.
 *
 * @return array<int, SendQueuedMessage>
 */
function regMailsPushed(string $templateKey): array
{
    Queue::assertPushedOn(
        'messaging',
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    );

    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    )->all();
}

function regMailsNotPushed(string $templateKey): void
{
    Queue::assertNotPushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    );
}

it('sends only registration.confirmed, not registration.submitted, when a free type auto-confirms at submission', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $type = RegistrationType::factory()->create();

    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsFreeSubmission());

    // registration.confirmed fires in the same request and is already the
    // receipt — a registration.submitted mail here would say nothing new.
    regMailsNotPushed('registration.submitted');

    $confirmed = regMailsPushed('registration.confirmed');
    expect($confirmed)->toHaveCount(1);
    $payload = $confirmed[0]->message->payload->toArray();
    expect($confirmed[0]->message->recipientId)->toBe($registrant->id)
        ->and($payload['registrationTypeName'])->toBe($type->name)
        ->and($payload['holderName'])->toBe('Ada Lovelace')
        ->and(str_contains($payload['registrationUrl'], '/my/registrations/'.$registration->id))->toBeTrue();
});

/**
 * Spec §6.3 (§13's 2026-09-11 amendment): the confirmation mail is the one
 * place Registration attaches a calendar file, built from its own
 * `registration_event_summaries` projection through the shared
 * `CalendarFile` encoder in Platform — Registration may not import Event
 * (ADR-0004), so it never touches `Konventix\Event\Models\Event`.
 * `registrationTypeEvent()` (tests/Helpers.php) is the module's existing,
 * documented way to seed an `EventSummary` row: it fires `EventCreated`
 * rather than inventing one, and `EventCreated` already carries the
 * `startsAt`/`endsAt`/`timezone` the extended projector copies across.
 */
it('attaches the event calendar file to the confirmation mail, named for the event', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $eventId = registrationTypeEvent($brand);
    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsFreeSubmission());

    $confirmed = regMailsPushed('registration.confirmed');
    $attachments = $confirmed[0]->message->attachments;

    expect($attachments)->not->toBeNull()
        ->and($attachments->items())->toHaveCount(1);

    $attachment = $attachments->items()[0];

    expect($attachment->as)->toBe('sxlan-2027.ics')
        ->and($attachment->mime)->toBe('text/calendar')
        ->and($attachment->content)->toContain('BEGIN:VCALENDAR')
        ->and($attachment->content)->toContain('SUMMARY:SXLan 2027');
});

it('sends registration.submitted with nextStep=approval for a type requiring approval', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $type = RegistrationType::factory()->requiringApproval()->create();

    app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsFreeSubmission());

    $submitted = regMailsPushed('registration.submitted');
    expect($submitted)->toHaveCount(1);
    expect($submitted[0]->message->payload->toArray()['nextStep'])->toBe('approval');

    // Not yet approved: no confirmation mail.
    regMailsNotPushed('registration.confirmed');
});

it('sends no registration.submitted for an instant on_payment type: payment confirms it (D-CHK-04)', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Event::fake([RegistrationSettlementRequested::class]);
    Queue::fake()->except(CallQueuedListener::class);

    $type = regMailsInstantOnPaymentType();

    app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());

    // The buyer is sent to the checkout; "you still need to pay" before they
    // have even seen it is the first of several mails to someone who may
    // never pay, and `registration.confirmed` follows the payment.
    regMailsNotPushed('registration.submitted');
});

it('sends registration.submitted with nextStep=invoice for an invoice-settled type that needs no approval', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Event::fake([RegistrationSettlementRequested::class]);
    Queue::fake()->except(CallQueuedListener::class);

    $type = regMailsInvoiceNoApprovalType();

    app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());

    $submitted = regMailsPushed('registration.submitted');
    expect($submitted)->toHaveCount(1);
    expect($submitted[0]->message->payload->toArray()['nextStep'])->toBe('invoice');
});

it('sends registration.approved with nextStep=invoice, then registration.confirmed, for the exhibitor profile', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Event::fake([RegistrationSettlementRequested::class]);
    Queue::fake()->except(CallQueuedListener::class);

    $type = RegistrationType::factory()->invoiceSettled()->create();

    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());

    expect($submittedNextStep = regMailsPushed('registration.submitted')[0]->message->payload->toArray()['nextStep'])->toBe('approval');

    app(ApproveRegistration::class)->handle($registration, (string) Str::ulid());

    $approved = regMailsPushed('registration.approved');
    expect($approved)->toHaveCount(1)
        ->and($approved[0]->message->recipientId)->toBe($registrant->id)
        ->and($approved[0]->message->payload->toArray()['nextStep'])->toBe('invoice');

    expect(regMailsPushed('registration.confirmed'))->toHaveCount(1);
});

it('sends registration.rejected with the raw reasonCode as reason', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $type = RegistrationType::factory()->requiringApproval()->create();
    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsFreeSubmission());

    app(RejectRegistration::class)->handle($registration, (string) Str::ulid(), 'capacity');

    $rejected = regMailsPushed('registration.rejected');
    expect($rejected)->toHaveCount(1)
        ->and($rejected[0]->message->recipientId)->toBe($registrant->id)
        ->and($rejected[0]->message->payload->toArray()['reason'])->toBe('capacity');
});

it('sends no registration.cancelled when a cart line dies on a never-paid registration (D-CHK-03)', function (CartHoldEnded $reason): void {
    // `cart_expired`: the buyer walked away. `cart_line_removed` (#220): they
    // swapped the type in the cart, seconds before buying. Neither was ever a
    // purchase, so neither is told their registration was cancelled.
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Event::fake([RegistrationSettlementRequested::class]);
    Queue::fake()->except(CallQueuedListener::class);

    $type = regMailsInstantOnPaymentType();
    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());

    app(CancelPendingRegistrationForCart::class)->handle($brand->id, $registration->id, $reason);

    expect($registration->fresh()->status)->toBe(RegistrationStatus::Cancelled)
        ->and($registration->fresh()->reason_code)->toBe($reason->value);
    regMailsNotPushed('registration.cancelled');
})->with([
    'cart_expired' => [CartHoldEnded::Expired],
    'cart_line_removed' => [CartHoldEnded::Removed],
]);

it('still sends registration.cancelled with a cart reason when the registration was paid', function (CartHoldEnded $reason): void {
    // The cart action refuses a paid registration, so this reaches the mail
    // through `CancelRegistration` directly: the refund sentence must still go
    // out, whatever the reason code says.
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Event::fake([RegistrationSettlementRequested::class]);
    Queue::fake()->except(CallQueuedListener::class);

    $type = regMailsInstantOnPaymentType();
    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());
    $registration->forceFill(['payment_status' => PaymentStatus::Paid])->save();

    app(CancelRegistration::class)->handle($registration, $registrant->id, $reason->value);

    $cancelled = regMailsPushed('registration.cancelled');
    expect($cancelled)->toHaveCount(1);
    $payload = $cancelled[0]->message->payload->toArray();
    expect($payload['cancelReason'])->toBe($reason->value)
        ->and($payload['wasPaid'])->toBeTrue();
})->with([
    'cart_expired' => [CartHoldEnded::Expired],
    'cart_line_removed' => [CartHoldEnded::Removed],
]);

it('still sends registration.cancelled to the buyer when an operator cancels an unpaid cart registration', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Event::fake([RegistrationSettlementRequested::class]);
    Queue::fake()->except(CallQueuedListener::class);

    $type = regMailsInstantOnPaymentType();
    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());

    app(CancelRegistration::class)->handle($registration, (string) Str::ulid(), 'duplicate');

    $cancelled = regMailsPushed('registration.cancelled');
    expect($cancelled)->toHaveCount(1)
        ->and($cancelled[0]->message->payload->toArray()['cancelReason'])->toBe('operator');
});

it('sends registration.cancelled with cancelReason=registrant when the registrant cancels themselves', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $type = RegistrationType::factory()->create();
    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsFreeSubmission());

    app(CancelRegistration::class)->handle($registration, $registrant->id, 'registrant-withdrew');

    $cancelled = regMailsPushed('registration.cancelled');
    expect($cancelled)->toHaveCount(1);
    expect($cancelled[0]->message->payload->toArray()['cancelReason'])->toBe('registrant');
});

it('sends registration.cancelled with cancelReason=operator and wasPaid=true when an organizer cancels a paid registration', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $type = RegistrationType::factory()->create();
    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsFreeSubmission());
    $registration->forceFill(['payment_status' => PaymentStatus::Paid])->save();

    app(CancelRegistration::class)->handle($registration, (string) Str::ulid(), 'no-show');

    $cancelled = regMailsPushed('registration.cancelled');
    expect($cancelled)->toHaveCount(1);
    $payload = $cancelled[0]->message->payload->toArray();
    expect($payload['cancelReason'])->toBe('operator')
        ->and($payload['wasPaid'])->toBeTrue();
});

it('logs a warning and still confirms the registration when the registrant has no resolvable address', function (): void {
    $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    Log::spy();

    $type = RegistrationType::factory()->create();

    // A registrant ULID with no `UserRegistered` behind it — Messaging's
    // recipient read model has nothing to resolve, the same gap
    // `PromoteFromWaitlist::notify()`'s docblock names. The state
    // transition must not roll back or crash for it.
    $registration = app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), regMailsFreeSubmission());

    expect($registration->status->value)->toBe('confirmed');
    Queue::assertNotPushed(SendQueuedMessage::class);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'could not be sent')
            && $context['registration_id'] === $registration->id);
});

// --- Body rendering: the branch-free templates plus the one place each
// branches (`@if`/`@elseif` on `nextStep`/`cancelReason`, `match()` on
// `reason`) — one check per template, in both registered locales.

it('greets by holder name when one is known, and plainly when it is not', function (): void {
    $confirmed = fn (?string $holderName): RegistrationMailData => new RegistrationMailData(
        registrationTypeName: 'Visitor Ticket',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        holderName: $holderName,
    );

    expect(regMailsRender('registration.confirmed', $confirmed('Max Mustermann')))
        ->toContain('<p>Hallo Max Mustermann,</p>');

    expect(regMailsRender('registration.confirmed', $confirmed(null)))
        ->toContain('<p>Hallo,</p>');

    expect(regMailsRender('registration.confirmed', $confirmed('Max Mustermann'), 'en'))
        ->toContain('<p>Hello Max Mustermann,</p>');
});

it('renders the nextStep=pay sentence in registration.submitted, in both locales', function (): void {
    $payload = new RegistrationMailData(
        registrationTypeName: 'Visitor Ticket',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        nextStep: 'pay',
    );

    expect(regMailsRender('registration.submitted', $payload))
        ->toContain('Bitte schließ die Zahlung ab');

    expect(regMailsRender('registration.submitted', $payload, 'en'))
        ->toContain('Please complete the payment');
});

it('renders every nextStep branch in registration.approved', function (string $nextStep, string $expected): void {
    $payload = new RegistrationMailData(
        registrationTypeName: 'Exhibitor Package',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        nextStep: $nextStep,
    );

    expect(regMailsRender('registration.approved', $payload))->toContain($expected);
})->with([
    'approval' => ['approval', 'Wir prüfen deine Anmeldung und melden uns.'],
    'pay' => ['pay', 'Bitte schließ die Zahlung ab'],
    'invoice' => ['invoice', 'Du bekommst eine Rechnung per E-Mail.'],
    'confirmed' => ['confirmed', 'Deine Anmeldung ist bestätigt.'],
]);

it('maps a known rejection reason and falls back to the raw code for one it does not know, in both locales', function (): void {
    $known = new RegistrationMailData(
        registrationTypeName: 'Visitor Ticket',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        reason: 'capacity',
    );
    $unknown = new RegistrationMailData(
        registrationTypeName: 'Visitor Ticket',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        reason: 'a-code-nobody-mapped-yet',
    );

    expect(regMailsRender('registration.rejected', $known))
        ->toContain('Die Kapazität war ausgeschöpft.');

    expect(regMailsRender('registration.rejected', $known, 'en'))
        ->toContain('Capacity was exhausted.');

    expect(regMailsRender('registration.rejected', $unknown))
        ->toContain('Grund: a-code-nobody-mapped-yet</p>');
});

it('renders the cart_expired cancellation sentence, in both locales', function (): void {
    $payload = new RegistrationMailData(
        registrationTypeName: 'Visitor Ticket',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        cancelReason: 'cart_expired',
    );

    expect(regMailsRender('registration.cancelled', $payload))
        ->toContain('Deine Reservierung ist abgelaufen, bevor die Zahlung einging.');

    expect(regMailsRender('registration.cancelled', $payload, 'en'))
        ->toContain('Your reservation expired before payment was received.');
});

it('renders the removal cancellation sentence rather than the expiry one, in both locales (#220)', function (): void {
    $payload = new RegistrationMailData(
        registrationTypeName: 'Visitor Ticket',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        cancelReason: 'cart_line_removed',
    );

    expect(regMailsRender('registration.cancelled', $payload))
        ->toContain('Du hast diese Anmeldung aus deinem Warenkorb entfernt.')
        ->not->toContain('abgelaufen');

    expect(regMailsRender('registration.cancelled', $payload, 'en'))
        ->toContain('You removed this registration from your cart.')
        ->not->toContain('expired');
});

it('renders the registrant-vs-operator cancellation phrasing and the refund sentence when wasPaid', function (): void {
    $byRegistrant = new RegistrationMailData(
        registrationTypeName: 'Visitor Ticket',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        cancelReason: 'registrant',
    );
    $byOperatorPaid = new RegistrationMailData(
        registrationTypeName: 'Visitor Ticket',
        registrationUrl: 'https://brand.example.test/my/registrations/abc',
        cancelReason: 'operator',
        wasPaid: true,
    );

    expect(regMailsRender('registration.cancelled', $byRegistrant))
        ->toContain('auf deinen Wunsch')
        ->not->toContain('Gutschrift');

    expect(regMailsRender('registration.cancelled', $byOperatorPaid))
        ->toContain('durch den Veranstalter')
        ->toContain('Gutschrift');
});

/**
 * #210 acceptance point 5. An `instant` settlement becomes a cart line
 * rather than an order (ADR-0080), and for every
 * gate but `on_payment` the person is not standing in the shop when that
 * happens — the confirmation mail is the only push they get. It has to say
 * where the money is paid and how long the hold lasts, or the twenty minutes
 * run out on a page nobody was sent to.
 */
it('names the cart and its hold deadline in registration.confirmed when the settlement went to the cart', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnSubmit)
        ->priced(unitAmountNet: '30.00')
        ->create();

    app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());

    $confirmed = regMailsPushed('registration.confirmed');
    expect($confirmed)->toHaveCount(1);

    $payload = $confirmed[0]->message->payload->toArray();
    expect($payload['cartUrl'])->toContain('/cart')
        ->and($payload['cartHoldExpiresAt'])->not->toBeNull();

    expect(regMailsRender('registration.confirmed', $confirmed[0]->message->payload))
        ->toContain('Warenkorb')
        ->toContain($payload['cartUrl'])
        ->toContain($payload['cartHoldExpiresAt']);

    expect(regMailsRender('registration.confirmed', $confirmed[0]->message->payload, 'en'))
        ->toContain('cart')
        ->toContain($payload['cartUrl']);
});

it('leaves the confirmed mail free of any cart wording on the invoice and shop-off paths', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Event::fake([RegistrationSettlementRequested::class]);
    Queue::fake()->except(CallQueuedListener::class);

    // Shop off: `CreateOrderOnSettlementRequested` places an order, and the
    // pay link on the registration page is the way to it.
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnSubmit)
        ->priced(unitAmountNet: '30.00')
        ->create();

    app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());

    $payload = regMailsPushed('registration.confirmed')[0]->message->payload;

    expect($payload->toArray()['cartUrl'])->toBeNull()
        ->and($payload->toArray()['cartHoldExpiresAt'])->toBeNull();

    expect(regMailsRender('registration.confirmed', $payload))
        ->not->toContain('Warenkorb');
});

it('says nothing about a cart in the confirmation mail once the cart has been paid', function (): void {
    // The `on_payment` flow with the shop on: the line goes into the cart at
    // submission, the registrant pays it there *within* the hold, and the
    // payment is what confirms. The hold's stamp is still in the future at
    // that moment, so "reserved until …" would greet a payer who had just
    // paid — the mail has to read the payment, not the clock.
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $type = regMailsInstantOnPaymentType();
    $registration = app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsBilledSubmission());

    expect($registration->refresh()->cart_hold_expires_at)->not->toBeNull();

    app(RecordOrderPaidForRegistration::class)->handle($registration->id, $brand->id);

    $payload = regMailsPushed('registration.confirmed')[0]->message->payload;

    expect($payload->toArray()['cartUrl'])->toBeNull()
        ->and($payload->toArray()['cartHoldExpiresAt'])->toBeNull()
        ->and($registration->refresh()->cart_hold_expires_at)->toBeNull();

    expect(regMailsRender('registration.confirmed', $payload))
        ->not->toContain('Warenkorb');
});

it('renders a confirmation mail enqueued before the cart fields existed', function (): void {
    // A message already on the queue, or replayed from the delivery log,
    // carries a payload with no `cartUrl` key at all. `@if ($cartUrl)` on a
    // missing variable is an ErrorException, i.e. a send that dies rather
    // than a mail without a paragraph.
    $body = app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: (string) Str::ulid(),
        recipientId: (string) Str::ulid(),
        recipientEmail: 'registrant@example.test',
        recipientLocale: 'de',
        templateKey: 'registration.confirmed',
        payload: new RegistrationMailsLegacyConfirmedPayload(
            registrationTypeName: 'Visitor Ticket',
            registrationUrl: 'https://brand.example.test/my/registrations/abc',
        ),
        channel: Channel::Mail->value,
    ))->body;

    expect($body)->toContain('ist bestätigt.')
        ->not->toContain('Warenkorb');
});

// The hero (#292): the event's banner from this module's own summary,
// resolved through the media library, heads every lifecycle mail — and a
// picture that no longer resolves costs nothing but the picture.
it('heads the confirmation mail with the event banner, and sends without one when it is missing or gone', function (): void {
    $brand = $this->withBrand();
    $registrant = regMailsRecipient($brand->id);
    Queue::fake()->except(CallQueuedListener::class);

    $eventId = registrationTypeEvent($brand);
    $type = RegistrationType::factory()->create(['event_id' => $eventId]);
    $banner = MediaItem::factory()->create(['brand_id' => $brand->id, 'alt_text' => 'The hall']);
    EventSummary::withoutBrandScope()->where('event_id', $eventId)->update(['banner_media_id' => $banner->id]);

    app(SubmitRegistration::class)->handle($type, $registrant->id, regMailsFreeSubmission());

    $message = regMailsPushed('registration.confirmed')[0]->message;

    expect($message->heroImageUrl)->toBeString()->toContain($banner->path)
        ->and($message->heroImageAlt)->toBe('The hall');

    // Gone: the summary still names it, the library no longer knows it.
    Queue::fake()->except(CallQueuedListener::class);
    EventSummary::withoutBrandScope()->where('event_id', $eventId)->update(['banner_media_id' => (string) Str::ulid()]);
    $again = regMailsRecipient($brand->id);

    app(SubmitRegistration::class)->handle($type, $again->id, regMailsFreeSubmission());

    $message = regMailsPushed('registration.confirmed')[0]->message;

    expect($message->heroImageUrl)->toBeNull()
        ->and($message->heroImageAlt)->toBeNull();
});
