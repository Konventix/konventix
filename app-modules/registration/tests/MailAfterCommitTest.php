<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Listeners\SendOrderConfirmationOnOrderPlaced;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Registration\Listeners\MailOnRegistrationConfirmed;
use Konventix\Registration\Listeners\MailOnRegistrationSubmitted;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * 0.24.2 A4b: the registration mails are queued after commit. Helper names
 * prefixed `mailAfterCommit*` (process-global).
 */
function mailAfterCommitSubmitted(string $brandId): RegistrationSubmitted
{
    $user = User::factory()->create();
    event(new UserRegistered(
        userId: $user->id,
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Invoice)
        ->confirmationGate(ConfirmationGate::OnSubmit)
        ->priced(unitAmountNet: '250.00')
        ->create();
    $registration = Registration::factory()->forType($type)->forRegistrant($user->id)->create();

    return new RegistrationSubmitted(
        registrationId: $registration->id,
        registrationTypeId: $type->id,
        eventId: $type->event_id,
        brandId: $brandId,
        registrantUserId: $user->id,
        settlement: $type->settlement->value,
        confirmationGate: $type->confirmation_gate->value,
        submittedAt: now()->toIso8601String(),
    );
}

it('queues the three mail listeners after commit', function (): void {
    foreach ([MailOnRegistrationSubmitted::class, MailOnRegistrationConfirmed::class, SendOrderConfirmationOnOrderPlaced::class] as $class) {
        expect(is_subclass_of($class, ShouldQueue::class))->toBeTrue("{$class} must be queued")
            ->and((new ReflectionClass($class))->getProperty('afterCommit')->getDefaultValue())->toBeTrue();
    }
});

it('writes no mail row before the surrounding transaction commits, and exactly one after', function (): void {
    $brand = $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    $event = mailAfterCommitSubmitted($brand->id);
    $before = MessageRecord::withoutBrandScope()->count();

    DB::transaction(function () use ($event, $before): void {
        event($event);

        expect(MessageRecord::withoutBrandScope()->count())->toBe($before);
    });

    expect(MessageRecord::withoutBrandScope()->count())->toBe($before + 1);
});

it('writes no mail row at all when the transaction rolls back', function (): void {
    $brand = $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    $event = mailAfterCommitSubmitted($brand->id);
    $before = MessageRecord::withoutBrandScope()->count();

    try {
        DB::transaction(function () use ($event): void {
            event($event);

            throw new RuntimeException('submission refused');
        });
    } catch (RuntimeException) {
    }

    expect(MessageRecord::withoutBrandScope()->count())->toBe($before);
});

it('keeps an imported submission suppressed even though the mail runs in a worker', function (): void {
    $brand = $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    $base = mailAfterCommitSubmitted($brand->id);

    event(new RegistrationSubmitted(
        registrationId: $base->registrationId,
        registrationTypeId: $base->registrationTypeId,
        eventId: $base->eventId,
        brandId: $base->brandId,
        registrantUserId: $base->registrantUserId,
        settlement: $base->settlement,
        confirmationGate: $base->confirmationGate,
        submittedAt: $base->submittedAt,
        imported: true,
    ));

    expect(MessageRecord::withoutBrandScope()->where('status_reason', 'suppressed_import')->count())->toBe(1);
});

function mailAfterCommitConfirmed(RegistrationSubmitted $base, bool $imported = false): RegistrationConfirmed
{
    return new RegistrationConfirmed(
        registrationId: $base->registrationId,
        registrationTypeId: $base->registrationTypeId,
        eventId: $base->eventId,
        brandId: $base->brandId,
        registrantUserId: $base->registrantUserId,
        confirmedAt: now()->toIso8601String(),
        grants: [],
        imported: $imported,
    );
}

function mailAfterCommitOrderPlaced(string $brandId): OrderPlaced
{
    $payer = User::factory()->create();
    event(new UserRegistered(
        userId: $payer->id,
        brandId: $brandId,
        email: $payer->email,
        displayName: $payer->name,
        username: $payer->username,
        locale: $payer->locale,
        registeredAt: now()->toIso8601String(),
    ));
    $order = Order::factory()->create(['settles_type' => 'cart', 'payer_user_id' => $payer->id]);
    OrderLine::factory()->forOrder($order)->create();

    return new OrderPlaced(
        orderId: $order->id,
        brandId: $brandId,
        settlesType: 'cart',
        settlesId: (string) Str::ulid(),
        totalNet: '30.00',
        totalGross: '35.70',
        currency: 'EUR',
        placedAt: now()->toIso8601String(),
    );
}

it('writes the confirmation mail row only after commit, and none on rollback', function (): void {
    $brand = $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    $event = mailAfterCommitConfirmed(mailAfterCommitSubmitted($brand->id));
    $before = MessageRecord::withoutBrandScope()->count();

    DB::transaction(function () use ($event, $before): void {
        event($event);

        expect(MessageRecord::withoutBrandScope()->count())->toBe($before);
    });

    expect(MessageRecord::withoutBrandScope()->count())->toBe($before + 1);

    try {
        DB::transaction(function () use ($event): void {
            event(mailAfterCommitConfirmed(mailAfterCommitSubmitted($event->brandId)));

            throw new RuntimeException('refused');
        });
    } catch (RuntimeException) {
    }

    expect(MessageRecord::withoutBrandScope()->count())->toBe($before + 1);
});

it('keeps an imported confirmation suppressed in the worker', function (): void {
    $brand = $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    $event = mailAfterCommitConfirmed(mailAfterCommitSubmitted($brand->id), imported: true);

    event($event);

    expect(MessageRecord::withoutBrandScope()->where('status_reason', 'suppressed_import')->count())->toBe(1);
});

it('writes the order confirmation row only after commit, and none on rollback', function (): void {
    $brand = $this->withBrand();
    Queue::fake()->except(CallQueuedListener::class);
    $event = mailAfterCommitOrderPlaced($brand->id);
    $before = MessageRecord::withoutBrandScope()->count();

    try {
        DB::transaction(function () use ($event): void {
            event($event);

            throw new RuntimeException('refused');
        });
    } catch (RuntimeException) {
    }

    expect(MessageRecord::withoutBrandScope()->count())->toBe($before);

    DB::transaction(function () use ($event, $before): void {
        event($event);

        expect(MessageRecord::withoutBrandScope()->count())->toBe($before);
    });

    expect(MessageRecord::withoutBrandScope()->where('template_key', 'commerce.order-confirmation')->count())->toBe(1);
});

it('is idempotent: a retried listener writes one row, not two', function (): void {
    $brand = $this->withBrand();
    Queue::fake();
    $submitted = mailAfterCommitSubmitted($brand->id);
    $confirmed = mailAfterCommitConfirmed($submitted);
    $placed = mailAfterCommitOrderPlaced($brand->id);

    foreach (range(1, 2) as $attempt) {
        app(MailOnRegistrationSubmitted::class)->handle($submitted);
        app(MailOnRegistrationConfirmed::class)->handle($confirmed);
        app(SendOrderConfirmationOnOrderPlaced::class)->handle($placed);
    }

    foreach (['registration.submitted', 'registration.confirmed', 'commerce.order-confirmation'] as $template) {
        expect(MessageRecord::withoutBrandScope()->where('template_key', $template)->count())->toBe(1, $template);
    }
});

it('logs an error when a mail is lost after its retries', function (): void {
    $brand = $this->withBrand();
    $submitted = mailAfterCommitSubmitted($brand->id);
    Log::spy();

    app(MailOnRegistrationSubmitted::class)->failed($submitted, new RuntimeException('boom'));
    app(MailOnRegistrationConfirmed::class)->failed(mailAfterCommitConfirmed($submitted), new RuntimeException('boom'));
    app(SendOrderConfirmationOnOrderPlaced::class)->failed(mailAfterCommitOrderPlaced($brand->id), new RuntimeException('boom'));

    Log::shouldHaveReceived('error')->times(3);
});
