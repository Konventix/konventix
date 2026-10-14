<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Validation\ValidationException;
use Konventix\Event\Actions\AnnounceEvent;
use Konventix\Event\Actions\AssignVenue;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Actions\SyncEventDays;
use Konventix\Event\Actions\UnassignVenue;
use Konventix\Event\Actions\UpdateEventDetails;
use Konventix\Event\Data\EventData;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\VenueAssigned;
use Konventix\Event\Exceptions\IllegalEventStateTransitionException;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;

function eventFormData(string $slug = 'sxlan-2027'): EventData
{
    return new EventData(
        name: 'SXLan 2027',
        slug: $slug,
        description: 'The LAN.',
        startsAt: '2027-05-14 18:00:00',
        endsAt: '2027-05-16 14:00:00',
        timezone: 'Europe/Berlin',
        visibility: EventVisibility::Public,
        reentryPolicy: ReentryPolicy::Unlimited,
        predecessorEventId: null,
    );
}

it('creates an event with days under an explicit brand', function (): void {
    $brand = $this->withBrand();

    EventBus::fake([EventCreated::class, EventDaysChanged::class]);

    $event = app(CreateEvent::class)->handle($brand->getKey(), eventFormData(), [
        ['date' => '2027-05-15', 'label' => 'Main day'],
        ['date' => '2027-05-14', 'label' => null],
    ]);

    expect($event->brand_id)->toBe($brand->getKey())
        ->and($event->reentry_policy)->toBe(ReentryPolicy::Unlimited)
        ->and($event->days)->toHaveCount(2)
        // Sequence derives from date order, not input order.
        ->and($event->days[0]->date->toDateString())->toBe('2027-05-14')
        ->and($event->days[0]->sequence)->toBe(1)
        ->and($event->days[1]->label)->toBe('Main day');

    EventBus::assertDispatched(EventCreated::class, fn (EventCreated $e): bool => $e->slug === 'sxlan-2027');
    EventBus::assertDispatched(EventDaysChanged::class, fn (EventDaysChanged $e): bool => count($e->days) === 2
        && $e->days[0]['sequence'] === 1);
});

it('refuses a duplicate slug within the brand', function (): void {
    $brand = $this->withBrand();

    app(CreateEvent::class)->handle($brand->getKey(), eventFormData());
    app(CreateEvent::class)->handle($brand->getKey(), eventFormData());
})->throws(ValidationException::class);

it('keeps day ULIDs stable across a re-sync and emits the full new set', function (): void {
    $brand = $this->withBrand();

    $event = app(CreateEvent::class)->handle($brand->getKey(), eventFormData(), [
        ['date' => '2027-05-14', 'label' => null],
        ['date' => '2027-05-15', 'label' => null],
    ]);

    $keptDayId = $event->days[0]->id;

    EventBus::fake([EventDaysChanged::class]);

    // Drop the 15th, keep the 14th (relabelled), add the 16th.
    $event = app(SyncEventDays::class)->handle($event, [
        ['date' => '2027-05-16', 'label' => null],
        ['date' => '2027-05-14', 'label' => 'Arrival'],
    ]);

    expect($event->days)->toHaveCount(2)
        // Admission references days by ULID — a kept date keeps its identity.
        ->and($event->days[0]->id)->toBe($keptDayId)
        ->and($event->days[0]->label)->toBe('Arrival')
        ->and($event->days[1]->date->toDateString())->toBe('2027-05-16');

    EventBus::assertDispatchedTimes(EventDaysChanged::class, 1);
});

it('assigns venues with a single primary and demotes on promotion', function (): void {
    $this->withBrand();

    $event = Event::factory()->create();
    $first = Venue::factory()->create();
    $second = Venue::factory()->create();

    EventBus::fake([VenueAssigned::class]);

    app(AssignVenue::class)->handle($event, $first, isPrimary: true);
    app(AssignVenue::class)->handle($event, $second, isPrimary: true);

    $event->refresh()->load('venues');

    expect($event->venues)->toHaveCount(2)
        ->and($event->primaryVenue()?->id)->toBe($second->id);

    EventBus::assertDispatched(VenueAssigned::class, fn (VenueAssigned $e): bool => $e->venueId === $second->id && $e->isPrimary);

    app(UnassignVenue::class)->handle($event, $second);

    expect($event->refresh()->venues)->toHaveCount(1)
        ->and($event->primaryVenue())->toBeNull();
});

it('walks Draft → Announced → Published → Running through the actions', function (): void {
    $this->withBrand();

    $event = Event::factory()->create();

    EventBus::fake([EventStarted::class]);

    $event = app(AnnounceEvent::class)->handle($event);
    expect($event->state)->toBe(EventLifecycleState::Announced);

    $event = app(PublishEvent::class)->handle($event);
    expect($event->state)->toBe(EventLifecycleState::Published);

    $event = app(StartEvent::class)->handle($event);
    expect($event->state)->toBe(EventLifecycleState::Running);

    EventBus::assertDispatched(EventStarted::class);
});

it('refuses to start an event that is not published', function (): void {
    $this->withBrand();

    app(StartEvent::class)->handle(Event::factory()->create());
})->throws(IllegalEventStateTransitionException::class);

it('announces the banner on EventCreated and EventDetailsUpdated', function (): void {
    $brand = $this->withBrand();
    $banner = MediaItem::factory()->create(['brand_id' => $brand->id]);
    EventBus::fake([EventCreated::class, EventDetailsUpdated::class]);

    $data = eventFormData('banner-2027');
    $event = app(CreateEvent::class)->handle($brand->getKey(), new EventData(
        name: $data->name,
        slug: $data->slug,
        description: $data->description,
        startsAt: $data->startsAt,
        endsAt: $data->endsAt,
        timezone: $data->timezone,
        visibility: $data->visibility,
        reentryPolicy: $data->reentryPolicy,
        bannerMediaId: $banner->id,
    ));

    EventBus::assertDispatched(EventCreated::class, fn (EventCreated $e): bool => $e->bannerMediaId === $banner->id);

    app(UpdateEventDetails::class)->handle($event, new EventData(
        name: $data->name,
        slug: $data->slug,
        description: $data->description,
        startsAt: $data->startsAt,
        endsAt: $data->endsAt,
        timezone: $data->timezone,
        visibility: $data->visibility,
        reentryPolicy: $data->reentryPolicy,
        bannerMediaId: null,
    ));

    EventBus::assertDispatched(EventDetailsUpdated::class, fn (EventDetailsUpdated $e): bool => $e->bannerMediaId === null);
    expect($event->fresh()->banner_media_id)->toBeNull();
});

function eventTicketImageData(EventData $base, ?string $bannerMediaId, ?string $ticketImageMediaId): EventData
{
    return new EventData(
        name: $base->name,
        slug: $base->slug,
        description: $base->description,
        startsAt: $base->startsAt,
        endsAt: $base->endsAt,
        timezone: $base->timezone,
        visibility: $base->visibility,
        reentryPolicy: $base->reentryPolicy,
        bannerMediaId: $bannerMediaId,
        ticketImageMediaId: $ticketImageMediaId,
    );
}

it('stores, announces and clears the ticket image next to the banner, tracking its usage separately', function (): void {
    $brand = $this->withBrand();
    $picture = MediaItem::factory()->create(['brand_id' => $brand->id]);
    EventBus::fake([EventCreated::class, EventDetailsUpdated::class]);

    // The same picture as banner and ticket image: two usages, so removing
    // one does not release the other.
    $event = app(CreateEvent::class)->handle($brand->getKey(), eventTicketImageData(eventFormData('ticket-image-2027'), $picture->id, $picture->id));

    expect($event->fresh()->ticket_image_media_id)->toBe($picture->id);
    EventBus::assertDispatched(EventCreated::class, fn (EventCreated $e): bool => $e->ticketImageMediaId === $picture->id);
    expect($picture->usages()->count())->toBe(2);

    app(UpdateEventDetails::class)->handle($event, eventTicketImageData(eventFormData('ticket-image-2027'), $picture->id, null));

    EventBus::assertDispatched(EventDetailsUpdated::class, fn (EventDetailsUpdated $e): bool => $e->ticketImageMediaId === null && $e->bannerMediaId === $picture->id);
    expect($event->fresh()->ticket_image_media_id)->toBeNull()
        ->and($picture->usages()->count())->toBe(1);
});

it('refuses a ticket image from another brand', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $foreign = MediaItem::factory()->create(['brand_id' => $other->id]);

    $create = fn () => app(CreateEvent::class)->handle($brand->getKey(), eventTicketImageData(eventFormData('foreign-image'), null, $foreign->id));
    expect($create)->toThrow(ValidationException::class);

    $event = app(CreateEvent::class)->handle($brand->getKey(), eventFormData('own-image'));
    $update = fn () => app(UpdateEventDetails::class)->handle($event, eventTicketImageData(eventFormData('own-image'), null, $foreign->id));
    expect($update)->toThrow(ValidationException::class);
});

it('replays an old stored event without the ticket image field as null', function (): void {
    $event = new EventCreated('01J', 'brand', 'slug', 'Name', '2027-05-14 18:00:00', '2027-05-16 14:00:00', 'Europe/Berlin', null, 'public', 'banner');
    $updated = new EventDetailsUpdated('01J', 'brand', 'slug', 'Name');

    expect($event->ticketImageMediaId)->toBeNull()
        ->and($updated->ticketImageMediaId)->toBeNull();
});
