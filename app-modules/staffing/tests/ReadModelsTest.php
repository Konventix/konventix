<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDaysChanged;
use Konventix\Event\Events\EventPublished;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Events\EventStarted;
use Konventix\Event\Events\EventStartUndone;
use Konventix\Event\Events\EventUnpublished;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Staffing\Gdpr\StaffingGdprHandler;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * Staffing's read models (design §3.1): people and memberships from Identity's
 * events, event summaries from Event's — never a read of another module's
 * tables (ADR-0004). Projections are not gated on the module (Agenda's
 * precedent): a brand that switches Staffing on later already has its rows.
 */
it('projects a profile from registration and updates it from a profile change', function (): void {
    $brand = $this->withBrand();
    $userId = (string) Str::ulid();

    event(new UserRegistered($userId, $brand->getKey(), 'kim@example.test', 'Kim', 'kim', null, now()->toIso8601String()));

    expect(StafferProfile::query()->find($userId))->not->toBeNull()
        ->and(StafferProfile::query()->find($userId)?->listed)->toBeFalse();

    event(new UserProfileUpdated($userId, 'kim2@example.test', 'Kim K.', 'kimk', null, null, [], 'internal', true, null, now()->toIso8601String()));

    $profile = StafferProfile::query()->findOrFail($userId);
    expect($profile->display_name)->toBe('Kim K.')
        ->and($profile->username)->toBe('kimk')
        ->and($profile->email)->toBe('kim2@example.test')
        ->and($profile->listed)->toBeTrue();
});

it('projects a membership with its avatar per brand', function (): void {
    $brand = $this->withBrand();
    $userId = (string) Str::ulid();

    event(new BrandMembershipProfileUpdated($userId, $brand->getKey(), 'https://cdn.test/a.png', null, '2026-01-01T00:00:00+00:00', now()->toIso8601String()));
    event(new BrandMembershipProfileUpdated($userId, $brand->getKey(), 'https://cdn.test/b.png', null, '2026-01-01T00:00:00+00:00', now()->toIso8601String()));

    $rows = StafferMembership::withoutBrandScope()->where('user_id', $userId)->get();
    expect($rows)->toHaveCount(1)
        ->and($rows->first()?->avatar_url)->toBe('https://cdn.test/b.png')
        ->and($rows->first()?->brand_id)->toBe($brand->getKey());
});

it('projects an event summary creatable from a reschedule and keeps day sequence', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    // The replay never re-emits EventCreated: the row must come to life from a reschedule.
    event(new EventRescheduled(eventId: $eventId, startsAt: '2026-11-20 16:00:00', endsAt: '2026-11-22 12:00:00', timezone: 'Europe/Berlin', brandId: $brand->getKey()));
    event(new EventDaysChanged(eventId: $eventId, brandId: $brand->getKey(), days: [
        ['day_id' => 'd2', 'date' => '2026-11-21', 'sequence' => 2, 'label' => 'Samstag'],
        ['day_id' => 'd1', 'date' => '2026-11-20', 'sequence' => 1, 'label' => 'Freitag'],
    ]));
    event(new EventPublished(eventId: $eventId, brandId: $brand->getKey(), publishedAt: now()->toIso8601String()));

    $summary = EventSummary::withoutBrandScope()->where('event_id', $eventId)->firstOrFail();
    expect($summary->timezone)->toBe('Europe/Berlin')
        ->and($summary->state)->toBe('published')
        ->and(array_column($summary->programmeDays(), 'day_id'))->toBe(['d1', 'd2'])
        ->and($summary->dayCovering(CarbonImmutable::parse('2026-11-21 23:30', 'Europe/Berlin')))->toBe('d2')
        ->and($summary->dayCovering(CarbonImmutable::parse('2026-11-23 10:00', 'Europe/Berlin')))->toBeNull();
});

it('projects name and slug from creation and details updates', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    event(new EventCreated(eventId: $eventId, brandId: $brand->getKey(), slug: 'kon-fest', name: 'Kon Fest', startsAt: '2026-11-20 16:00:00', endsAt: '2026-11-22 12:00:00', timezone: 'Europe/Berlin', predecessorEventId: null));

    expect(EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('name'))->toBe('Kon Fest');
});

// Spec §6: the profile and the assignments a lead handed out are the
// subject's data too; erasure blanks the address and keeps the roster.
it('exports the profile and the assignments the subject made, and blanks the email on deletion', function (): void {
    $brand = $this->withBrand();
    $subjectId = (string) Str::ulid();
    $other = (string) Str::ulid();

    event(new UserRegistered($subjectId, $brand->getKey(), 'lead@example.test', 'Lea', 'lea', null, now()->toIso8601String()));
    $held = Assignment::factory()->create(['user_id' => $subjectId]);
    $given = Assignment::factory()->create(['user_id' => $other, 'assigned_by_user_id' => $subjectId]);
    Assignment::factory()->create(['user_id' => $other]);

    $handler = new StaffingGdprHandler;
    $export = $handler->exportFor(SubjectRef::forUser($subjectId));

    expect($export['profile']['email'] ?? null)->toBe('lead@example.test')
        ->and(array_column($export['assignments'], 'id'))->toBe([$held->id])
        ->and(array_column($export['assignments_made'], 'id'))->toBe([$given->id])
        ->and($export['assignments_made'][0]['assigned_by_user_id'])->toBe($subjectId);

    $handler->delete(SubjectRef::forUser($subjectId), DeletionMode::Anonymize);

    expect(StafferProfile::query()->findOrFail($subjectId)->email)->toBe('')
        ->and(Assignment::withoutBrandScope()->whereKey([$held->id, $given->id])->count())->toBe(2);
});

it('builds the read models from their factories', function (): void {
    $brand = $this->withBrand();
    $userId = (string) Str::ulid();

    $membership = StafferMembership::factory()->forUser($userId)->create();
    $summary = EventSummary::factory()->create();

    expect($membership->brand_id)->toBe($brand->getKey())
        ->and($membership->user_id)->toBe($userId)
        ->and($summary->brand_id)->toBe($brand->getKey())
        ->and($summary->programmeDays())->toHaveCount(2);
});

it('projects every lifecycle state of an event, unpublishing back to announced', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $at = now()->toIso8601String();
    $state = fn (): ?string => EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('state');

    event(new EventAnnounced($eventId, $brand->getKey(), $at));
    expect($state())->toBe('announced');
    event(new EventPublished($eventId, $brand->getKey(), $at));
    expect($state())->toBe('published');
    event(new EventUnpublished($eventId, $brand->getKey()));
    expect($state())->toBe('announced');
    event(new EventStarted($eventId, $brand->getKey(), $at));
    expect($state())->toBe('running');
    event(new EventStartUndone($eventId, $brand->getKey(), $at));
    expect($state())->toBe('published');
    event(new EventStarted($eventId, $brand->getKey(), $at));
    event(new EventConcluded($eventId, $brand->getKey(), $at));
    expect($state())->toBe('concluded');
    event(new EventCancelled($eventId, $brand->getKey(), 'weather', $at));
    expect($state())->toBe('cancelled');
    event(new EventArchived($eventId, $brand->getKey(), $at));
    expect($state())->toBe('archived');
});
