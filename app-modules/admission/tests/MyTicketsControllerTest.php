<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Events\EventConcluded;
use Konventix\Identity\Models\User;

/**
 * The holder's own tickets (design §4.1, §7): filtered entirely on
 * `admissions.holder_user_id` — the filter *is* the authorization, the
 * same shape `MyRegistrationsController::index` keeps for its own list. An
 * admission nobody has claimed through the existing claim links appears
 * here for nobody (ADR-0032, §13's 2026-09-11 amendment) — its ticket
 * reaches its buyer through `TicketDownloadController::buyer()` instead.
 */
it('lists only the signed-in account\'s own claimed, non-revoked admissions', function (): void {
    $this->withBrand();
    $holder = User::factory()->create();
    $stranger = User::factory()->create();

    $mine = Admission::factory()->create([
        'holder_user_id' => $holder->getKey(),
        'role' => 'visitor',
    ]);
    Admission::factory()->create(['holder_user_id' => $stranger->getKey()]);
    Admission::factory()->revoked()->create(['holder_user_id' => $holder->getKey()]);

    $this->actingAs($holder)
        ->get('/my/tickets')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admission/tickets/Index')
            ->has('tickets', 1)
            ->where('tickets.0.id', $mine->getKey())
            ->where('tickets.0.role', 'visitor'));
});

it('shows an unclaimed admission for nobody, including its own buyer', function (): void {
    $this->withBrand();
    $buyer = User::factory()->create();

    Admission::factory()->create([
        'buyer_user_id' => $buyer->getKey(),
        'holder_user_id' => null,
    ]);

    $this->actingAs($buyer)
        ->get('/my/tickets')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('tickets', 0)
            // …but under "tickets you manage" it is theirs to assign (#292).
            ->has('managed', 1)
            ->where('managed.0.holderUsername', null));
});

it('lists the tickets this person bought for others, named after their holders\' handles', function (): void {
    $this->withBrand();
    $buyer = User::factory()->create();
    $holder = ticketPerson(['display_name' => 'Grace Hopper', 'username' => 'grace']);

    Admission::factory()->create(['buyer_user_id' => $buyer->getKey(), 'holder_user_id' => $holder->id]);
    // Held by the buyer themselves: a ticket, not a managed one.
    Admission::factory()->create(['buyer_user_id' => $buyer->getKey(), 'holder_user_id' => $buyer->getKey()]);
    // Somebody else's purchase.
    Admission::factory()->create(['holder_user_id' => null]);

    $this->actingAs($buyer)
        ->get('/my/tickets')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('tickets', 1)
            ->has('managed', 1)
            // The handle, never the display name (ADR-0065).
            ->where('managed.0.holderUsername', 'grace')
            ->missing('managed.0.holderName'));
});

it('names and links the event from its own summary, and survives one that has not arrived', function (): void {
    $brand = $this->withBrand();
    $holder = User::factory()->create();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $unknownEventId = (string) Str::ulid();

    Admission::factory()->create(['holder_user_id' => $holder->getKey(), 'event_id' => $eventId, 'created_at' => now()->subMinute()]);
    Admission::factory()->create(['holder_user_id' => $holder->getKey(), 'event_id' => $unknownEventId]);

    $this->actingAs($holder)
        ->get('/my/tickets')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('tickets', 2)
            ->where('tickets.1.eventName', 'Kon Fest 2026')
            ->where('tickets.1.eventSlug', 'kon-fest-2026')
            // No summary yet: the ULID names it and nothing links it.
            ->where('tickets.0.eventName', $unknownEventId)
            ->where('tickets.0.eventSlug', null));
});

it('lists a staff admission that carries no registration at all', function (): void {
    $this->withBrand();
    $crew = User::factory()->create();

    Admission::factory()->create([
        'registration_id' => null,
        'holder_user_id' => $crew->getKey(),
        'role' => 'crew',
    ]);

    $this->actingAs($crew)
        ->get('/my/tickets')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('tickets', 1));
});

it('sends a signed-out visitor to log in', function (): void {
    $this->withBrand();

    $this->get('/my/tickets')->assertRedirect('/login');
});

it('adds "My tickets" to the account navigation', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/')
        ->assertInertia(function (AssertableInertia $page): void {
            $labels = collect($page->toArray()['props']['accountNav'])->pluck('label');

            expect($labels)->toContain('My tickets');
        });
});

it('marks a managed ticket nobody holds as assignable, until its event is over (#650, ADR-0092)', function (): void {
    $brand = $this->withBrand();
    $buyer = User::factory()->create();
    $holder = ticketPerson(['display_name' => 'Grace Hopper', 'username' => 'grace']);
    $openEvent = (string) Str::ulid();
    $closedEvent = (string) Str::ulid();
    ticketEventSummary($brand, $openEvent);
    ticketEventSummary($brand, $closedEvent);
    event(new EventConcluded($closedEvent, $brand->id, '2026-10-20T22:00:00+00:00'));

    $open = Admission::factory()->create(['event_id' => $openEvent, 'buyer_user_id' => $buyer->getKey(), 'holder_user_id' => null, 'created_at' => now()->subMinutes(3)]);
    $held = Admission::factory()->create(['event_id' => $openEvent, 'buyer_user_id' => $buyer->getKey(), 'holder_user_id' => $holder->id, 'created_at' => now()->subMinutes(2)]);
    $closed = Admission::factory()->create(['event_id' => $closedEvent, 'buyer_user_id' => $buyer->getKey(), 'holder_user_id' => null, 'created_at' => now()->subMinute()]);

    $this->actingAs($buyer)
        ->get('/my/tickets')
        ->assertInertia(function (AssertableInertia $page) use ($open, $held, $closed) {
            $managed = collect($page->toArray()['props']['managed'])->keyBy('id');

            expect($managed[$open->id]['assignable'])->toBeTrue()
                ->and($managed[$held->id]['assignable'])->toBeFalse()
                ->and($managed[$closed->id]['assignable'])->toBeFalse();
        });
});
