<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\HubLink;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Resources\Actions\CreateSeatClaims;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Queries\MyCrewTicketSeatQuery;
use Konventix\Resources\Support\BuildTicketSeat;

/**
 * The crew ticket shows the crew member's seat (#803 follow-up): the crew
 * ticket has no registration, the seat is the registration-level claim of the
 * system-managed crew-seat registration (`source = crew_seat`), and the ticket
 * button leads into that registration's picker.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('resources');
});

/**
 * @return array{scene: array<string, mixed>, crew: User, ticket: ResourceAdmission}
 */
function crewTicketScene(object $brand): array
{
    $scene = seatPickScene($brand);
    $scene['claim']->forceFill(['source' => ResourceClaim::SOURCE_CREW_SEAT])->save();

    $ticket = new ResourceAdmission([
        'id' => (string) Str::ulid(),
        'registration_id' => null,
        'event_id' => $scene['eventId'],
        'holder_user_id' => (string) $scene['user']->getKey(),
        'state' => ResourceAdmission::STATE_ASSIGNED,
    ]);
    $ticket->forceFill(['brand_id' => $brand->id])->save();

    return ['scene' => $scene, 'crew' => $scene['user'], 'ticket' => $ticket];
}

it('offers "choose a seat" on a crew ticket whose holder has an unplaced crew seat, into the registration picker', function (): void {
    ['scene' => $scene, 'crew' => $crew, 'ticket' => $ticket] = crewTicketScene($this->brand);
    $this->actingAs($crew);

    $seat = app(BuildTicketSeat::class)->handle($ticket->id);

    expect($seat)->not->toBeNull()
        ->and($seat->placeLabel)->toBeNull()
        ->and($seat->pickUrl)->toBe(route('resources.seating.pick', ['registration' => $scene['registrationId']], absolute: false))
        ->and($seat->eventClosed)->toBeFalse();
});

it('shows the place of a placed crew seat', function (): void {
    ['scene' => $scene, 'crew' => $crew, 'ticket' => $ticket] = crewTicketScene($this->brand);
    seatingBooking($scene['places'][0], $scene['window'], $scene['registrationId'], $scene['claim']);
    $scene['claim']->forceFill(['state' => ClaimState::Placed])->save();
    $this->actingAs($crew);

    $seat = app(BuildTicketSeat::class)->handle($ticket->id);

    expect($seat?->placeLabel)->toBe($scene['places'][0]->ref ?? $scene['places'][0]->label)
        ->and($seat->pickUrl)->not->toBeNull();
});

it('shows nothing on a crew ticket without a crew seat, with a revoked ticket, a released seat, or for somebody else', function (): void {
    ['scene' => $scene, 'crew' => $crew, 'ticket' => $ticket] = crewTicketScene($this->brand);
    $slot = app(BuildTicketSeat::class);
    $dispatcher = app(ActionDispatcher::class);

    // The same crew member with an ordinary seat claim but no crew marker.
    $scene['claim']->forceFill(['source' => null])->save();
    $this->actingAs($crew);
    expect($slot->handle($ticket->id))->toBeNull();

    $scene['claim']->forceFill(['source' => ResourceClaim::SOURCE_CREW_SEAT])->save();
    expect($slot->handle($ticket->id))->not->toBeNull();

    $this->actingAs(User::factory()->create());
    expect($slot->handle($ticket->id))->toBeNull()
        ->and($dispatcher->query(MyCrewTicketSeatQuery::class, $ticket->id)->exists())->toBeFalse();

    $this->actingAs($crew);
    $ticket->forceFill(['state' => ResourceAdmission::STATE_REVOKED])->save();
    expect($slot->handle($ticket->id))->toBeNull();

    $ticket->forceFill(['state' => ResourceAdmission::STATE_ASSIGNED])->save();
    $scene['claim']->forceFill(['state' => ClaimState::Released])->save();
    expect($slot->handle($ticket->id))->toBeNull();
});

it('keeps a normal ticket as it was and does not hand a normal ticket the crew path', function (): void {
    $scene = seatPickScene($this->brand);
    $holder = User::factory()->create();
    $admission = seatingAdmission($scene['registrationId'], $scene['eventId'], (string) $holder->getKey(), (string) $scene['user']->getKey());
    $this->actingAs($holder);

    $seat = app(BuildTicketSeat::class)->handle($admission->id);

    expect($seat?->admissionId)->toBe($admission->id)
        ->and($seat->pickUrl)->toBeNull()
        ->and(app(ActionDispatcher::class)->query(MyCrewTicketSeatQuery::class, $admission->id)->exists())->toBeFalse();
});

it('marks the claim of a crew seat grant from the payload source, and no other', function (): void {
    $eventId = (string) Str::ulid();
    $type = seatingCategory($eventId);
    $grant = ['kind' => 'seating', 'role' => 'seat', 'quantity' => 1, 'resource_type_id' => null, 'resource_type_ids' => [$type->getKey()], 'seating_mode' => 'pick', 'row_seats_min' => null, 'row_seats_max' => null];

    foreach ([[$grant + ['source' => 'crew_seat'], 'crew_seat'], [$grant, null]] as [$payload, $expected]) {
        $registrationId = (string) Str::ulid();
        app(ActionDispatcher::class)->as(Actor::system('resources:test'))
            ->dispatch(CreateSeatClaims::class, $registrationId, $eventId, $this->brand->id, (string) Str::ulid(), [$payload]);

        expect(seatingClaimFor($registrationId)->source)->toBe($expected);
    }
});

it('leads the hub\'s "My seat" to the crew seat whatever ticket the crew member checked in with (D-CRW-17)', function (): void {
    ['scene' => $scene, 'crew' => $crew] = crewTicketScene($this->brand);
    $this->actingAs($crew);

    // Checked in with another ticket of the same person, e.g. a place in a row ticket.
    $event = new ActiveEventData(
        eventId: $scene['eventId'], eventSlug: null, eventName: null, admissionId: (string) Str::ulid(),
        dayLabel: null, admittedAt: now()->toIso8601String(), windowEndsAt: null, onSite: true,
    );
    $link = app(HubRegistry::class)->all()
        ->first(fn (object $item): bool => $item instanceof HubLink && $item->key === 'resources.my-seat');

    expect(($link->url)($event, $crew))
        ->toBe(route('resources.seating.pick', ['registration' => $scene['registrationId']], absolute: false));

    // Without a crew seat the hub falls back to the checked-in ticket's own seat, here none.
    $scene['claim']->forceFill(['source' => null])->save();
    expect(($link->url)($event, $crew))->toBeNull();
});
