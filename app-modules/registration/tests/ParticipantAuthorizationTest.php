<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Registration\Actions\JoinWaitlist;
use Konventix\Registration\Actions\RequestSettlementAgain;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\InvitationToken;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;
use Konventix\Registration\Offers\InvitationReach;
use Konventix\Registration\Queries\MyRegistrationsQuery;
use Konventix\Registration\Queries\MyWaitlistOfferQuery;
use Konventix\Registration\Queries\PublicAttendeesQuery;
use Konventix\Registration\Queries\ReachableRegistrationTypeQuery;

/**
 * ADR-0015 step 2 for Registration's participant and public surfaces
 * (addendum §2.2, §2.3): the three participant Actions are a person acting
 * for themselves — one denial each (audited, logged, nothing written), one
 * allow each — and the four Queries hold only what the reader may see. The
 * HTTP side (404 for another person's row, §5 #1) is pinned in
 * MyRegistrationsTest, PayAgainTest and WaitlistTest.
 *
 * Helpers are prefixed `participantAuth`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function participantAuthLapsed(User $user): Registration
{
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->priced(unitAmountNet: '30.00')
        ->create();

    return Registration::factory()->forType($type)->forRegistrant((string) $user->getKey())->create([
        'status' => RegistrationStatus::Confirmed,
        'payment_status' => PaymentStatus::Pending,
        'confirmed_at' => now(),
        'payable_lapsed_at' => now()->subHour(),
        'billing_recipient_name' => 'Ada Lovelace',
        'billing_email' => 'ada@example.test',
    ]);
}

it('refuses SubmitRegistration for somebody else, audited', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();

    registrationAssertDenied(SubmitRegistration::class, $type, (string) Str::ulid(), emptySubmission());

    expect(Registration::query()->count())->toBe(0);
});

it('lets a person submit for themselves through the dispatcher', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();
    $user = User::factory()->create();
    $this->actingAs($user);

    $registration = app(ActionDispatcher::class)->dispatch(SubmitRegistration::class, $type, (string) $user->getKey(), emptySubmission());

    expect($registration)->toBeInstanceOf(Registration::class)
        ->and($registration->registrant_user_id)->toBe((string) $user->getKey());
});

it('refuses to convert somebody else\'s waitlist offer, even submitted for oneself', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();
    $entry = WaitlistEntry::factory()->forType($type)->offered()->create();
    $user = User::factory()->create();
    $this->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch(SubmitRegistration::class, $type, (string) $user->getKey(), emptySubmission(), fromWaitlist: $entry))
        ->toThrow(AuthorizationDenied::class);
    expect(Registration::query()->count())->toBe(0);
});

it('refuses JoinWaitlist for somebody else, audited', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();

    registrationAssertDenied(JoinWaitlist::class, $type, (string) Str::ulid(), emptySubmission());

    expect(WaitlistEntry::query()->count())->toBe(0);
});

it('lets a person join a waitlist for themselves through the dispatcher', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();
    $user = User::factory()->create();
    $this->actingAs($user);

    $entry = app(ActionDispatcher::class)->dispatch(JoinWaitlist::class, $type, (string) $user->getKey(), emptySubmission());

    expect($entry)->toBeInstanceOf(WaitlistEntry::class)
        ->and($entry->registrant_user_id)->toBe((string) $user->getKey());
});

it('refuses RequestSettlementAgain to anyone but the registrant, audited', function (): void {
    $this->withBrand();
    $registration = participantAuthLapsed(User::factory()->create());

    registrationAssertDenied(RequestSettlementAgain::class, $registration);

    expect($registration->fresh()->payable_lapsed_at)->not->toBeNull();
});

it('lets the registrant ask for a lapsed payable again through the dispatcher', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $registration = participantAuthLapsed($user);
    $this->actingAs($user);

    expect(app(ActionDispatcher::class)->dispatch(RequestSettlementAgain::class, $registration))->toBeTrue()
        ->and(RequestSettlementAgain::owesAgain($registration, $registration->registrationType()->first()))->toBeTrue();
});

it('reads only the actor\'s own registrations, and none for a system actor', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $mine = Registration::factory()->forRegistrant((string) $me->getKey())->create();
    $theirs = Registration::factory()->create();
    $this->actingAs($me);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(MyRegistrationsQuery::class)->pluck('id')->all())->toBe([$mine->id])
        ->and($dispatcher->query(MyRegistrationsQuery::class, $mine->id)->first()?->id)->toBe($mine->id)
        ->and($dispatcher->query(MyRegistrationsQuery::class, $theirs->id)->exists())->toBeFalse()
        ->and($dispatcher->as(Actor::system('registration:test'))->query(MyRegistrationsQuery::class)->exists())->toBeFalse();
});

it('reads only the actor\'s own waitlist offer', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $type = RegistrationType::factory()->create();
    $mine = WaitlistEntry::factory()->forType($type)->offered()->create(['registrant_user_id' => (string) $me->getKey()]);
    $theirs = WaitlistEntry::factory()->forType($type)->offered()->create();
    $this->actingAs($me);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(MyWaitlistOfferQuery::class, $mine->id)->value('id'))->toBe($mine->id)
        ->and($dispatcher->query(MyWaitlistOfferQuery::class, $theirs->id)->exists())->toBeFalse();
});

it('finds a registration type only under its own event', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(ReachableRegistrationTypeQuery::class, $type->event_id, $type->id)->value('id'))->toBe($type->id)
        ->and($dispatcher->query(ReachableRegistrationTypeQuery::class, (string) Str::ulid(), $type->id)->exists())->toBeFalse();
});

it('lets the invitation proof decide a non-public type after the Query found it', function (): void {
    $this->withBrand();
    $inviteOnly = RegistrationType::factory()->inviteOnly()->create();
    $usable = InvitationToken::factory()->forType($inviteOnly)->create();
    $revoked = InvitationToken::factory()->forType($inviteOnly)->create(['revoked_at' => now()]);

    expect(InvitationReach::allows($inviteOnly, null))->toBeFalse()
        ->and(InvitationReach::allows($inviteOnly, $usable->token))->toBeTrue()
        ->and(InvitationReach::allows($inviteOnly, $revoked->token))->toBeFalse()
        ->and(InvitationReach::allows(RegistrationType::factory()->create(), null))->toBeTrue();
});

it('reads only the events whose attendee list is switched on, as the public reader', function (): void {
    $this->withBrand();
    $shown = EventSummary::query()->create([
        'event_id' => (string) Str::ulid(),
        'name' => 'Open Con',
        'slug' => 'open-con',
        'attendee_list_visibility' => EventSummary::ATTENDEE_LIST_PUBLIC,
    ]);
    EventSummary::query()->create([
        'event_id' => (string) Str::ulid(),
        'name' => 'Closed Con',
        'slug' => 'closed-con',
        'attendee_list_visibility' => EventSummary::ATTENDEE_LIST_OFF,
    ]);

    $eventIds = app(ActionDispatcher::class)->as(Actor::system('registration:public'))
        ->query(PublicAttendeesQuery::class)
        ->pluck('event_id')
        ->all();

    expect($eventIds)->toBe([$shown->event_id]);
});
