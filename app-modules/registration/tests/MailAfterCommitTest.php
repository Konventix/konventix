<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Konventix\Commerce\Listeners\SendOrderConfirmationOnOrderPlaced;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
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
