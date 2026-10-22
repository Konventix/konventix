<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\SignupState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;

/**
 * What the page-builder blocks need to know about an event and a signup
 * (D-CMP-46): whether the event may be named on a page at all, and how a
 * signup reads to a visitor.
 */
it('reads a signup from the window and the limit, with both edges on the later side', function (): void {
    $this->withBrand();
    $this->freezeTime();
    $competition = Competition::factory()->make([
        'status' => CompetitionStatus::Published,
        'signup_opens_at' => now()->addMinute(),
        'signup_closes_at' => now()->addHour(),
        'max_entrants' => 2,
    ]);

    expect(SignupState::of($competition, 0))->toBe(SignupState::Upcoming);

    // The opening instant is already open; the closing instant is already closed.
    expect(SignupState::of($competition, 0, now()->addMinute()))->toBe(SignupState::Open)
        ->and(SignupState::of($competition, 1, now()->addMinutes(30)))->toBe(SignupState::Open)
        ->and(SignupState::of($competition, 2, now()->addMinutes(30)))->toBe(SignupState::Full)
        ->and(SignupState::of($competition, 5, now()->addMinutes(30)))->toBe(SignupState::Full)
        ->and(SignupState::of($competition, 0, now()->addHour()->subSecond()))->toBe(SignupState::Open)
        ->and(SignupState::of($competition, 0, now()->addHour()))->toBe(SignupState::Closed)
        // A closed window is closed whether or not it filled up.
        ->and(SignupState::of($competition, 2, now()->addHour()))->toBe(SignupState::Closed);
});

it('treats an unset window as open and an unset limit as room for everyone', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->make([
        'status' => CompetitionStatus::Published,
        'signup_opens_at' => null,
        'signup_closes_at' => null,
        'max_entrants' => null,
    ]);

    expect(SignupState::of($competition, 0))->toBe(SignupState::Open)
        ->and(SignupState::of($competition, 5000))->toBe(SignupState::Open);
});

it('lets the lifecycle decide everything past Published, whatever the dates say', function (): void {
    $this->withBrand();
    $window = ['signup_opens_at' => now()->subDay(), 'signup_closes_at' => now()->addDay(), 'max_entrants' => null];

    foreach ([
        [CompetitionStatus::SignupClosed, SignupState::Closed],
        [CompetitionStatus::Running, SignupState::Running],
        [CompetitionStatus::Finished, SignupState::Finished],
        [CompetitionStatus::Cancelled, SignupState::Cancelled],
    ] as [$status, $expected]) {
        expect(SignupState::of(Competition::factory()->make(['status' => $status, ...$window]), 0))->toBe($expected);
    }

    expect(SignupState::Open->acceptsEntries())->toBeTrue()
        ->and(SignupState::Full->acceptsEntries())->toBeFalse()
        ->and(SignupState::Open->isInsideWindow())->toBeTrue()
        ->and(SignupState::Full->isInsideWindow())->toBeTrue()
        ->and(SignupState::Upcoming->isInsideWindow())->toBeFalse()
        ->and(SignupState::Closed->isInsideWindow())->toBeFalse();
});

it('projects an event\'s visibility and lists only a public event whose tournaments are public', function (): void {
    $brand = $this->withBrand();
    $listed = competitionListedEvent($brand->getKey(), 'Public And Published');
    $unlisted = competitionListedEvent($brand->getKey(), 'Unlisted And Published', visibility: 'unlisted');
    $announced = competitionListedEvent($brand->getKey(), 'Public But Announced', published: false);
    $unknown = (string) Str::ulid();

    // An event that never carried a visibility (a row from before the column).
    event(new EventCreated(
        eventId: $unknown,
        brandId: $brand->getKey(),
        slug: 'event-old',
        name: 'Old Event',
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-22 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));
    event(new EventPublished(eventId: $unknown, brandId: $brand->getKey(), publishedAt: now()->toIso8601String()));

    expect(EventSummary::query()->listedPublicly()->orderBy('name')->pluck('event_id')->all())->toBe([$listed])
        ->and(EventSummary::query()->where('event_id', $listed)->firstOrFail()->isListedPublicly())->toBeTrue()
        ->and(EventSummary::query()->where('event_id', $unlisted)->firstOrFail()->isListedPublicly())->toBeFalse()
        ->and(EventSummary::query()->where('event_id', $announced)->firstOrFail()->isListedPublicly())->toBeFalse()
        ->and(EventSummary::query()->where('event_id', $unknown)->firstOrFail()->isListedPublicly())->toBeFalse()
        // The tournament pages' own rule is untouched: an unlisted event is reachable by link.
        ->and(EventSummary::query()->publiclyVisible()->whereIn('event_id', [$listed, $unlisted, $unknown])->count())->toBe(3);
});

it('follows an event as it turns unlisted and public again, and keeps what it knew when an update says nothing', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionListedEvent($brand->getKey());
    $visibility = fn (): ?string => EventSummary::query()->where('event_id', $eventId)->value('visibility');
    $details = fn (?string $visibility): EventDetailsUpdated => new EventDetailsUpdated(
        eventId: $eventId,
        brandId: $brand->getKey(),
        slug: 'event-'.strtolower($eventId),
        name: 'SXLan 2027',
        visibility: $visibility,
    );

    expect($visibility())->toBe('public');

    event($details('unlisted'));
    expect($visibility())->toBe('unlisted');

    // A payload from before the field existed says nothing and changes nothing.
    event($details(null));
    expect($visibility())->toBe('unlisted');

    event($details('public'));
    expect($visibility())->toBe('public');

    // A lifecycle event writes its state only.
    event(new EventAnnounced(eventId: $eventId, brandId: $brand->getKey(), announcedAt: now()->toIso8601String()));
    expect($visibility())->toBe('public');
});
