<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\ReleaseAssignment;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Gdpr\StaffingGdprHandler;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;
use Konventix\Staffing\Public\CrewSection;
use Laravel\Pennant\Feature;

/*
 * The public crew section on the event landing page (#130, design §4.6):
 * who is on the crew, by team, for the people who allow being listed —
 * handles only (ADR-0065), never an address.
 */

it('lists teams with listable accepted members and marks who is on duty now', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', 'front-of-house', false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id))); // 18:00–22:00 Berlin
    $role = $shift->shiftRoles()->firstOrFail();
    [$listed, $hidden] = [(string) Str::ulid(), (string) Str::ulid()];
    StafferProfile::query()->create(['id' => $listed, 'display_name' => 'Ada', 'username' => 'ada', 'email' => 'a@x.test', 'listed' => true]);
    StafferProfile::query()->create(['id' => $hidden, 'display_name' => 'Bo', 'username' => 'bo', 'email' => 'b@x.test', 'listed' => false]);
    StafferMembership::query()->create(['user_id' => $listed, 'avatar_url' => 'https://cdn.test/ada.png']);
    app(ClaimShiftRole::class)->handle($role, $listed);
    app(ClaimShiftRole::class)->handle($role, $hidden);

    $crew = app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), CarbonImmutable::parse('2026-11-20 19:00', 'Europe/Berlin'));

    expect($crew?->teams[0]->name)->toBe('Entrance')
        ->and($crew?->teams[0]->members)->toHaveCount(1)
        ->and($crew?->teams[0]->members[0]->handle)->toBe('ada')
        ->and($crew?->teams[0]->members[0]->avatarUrl)->toBe('https://cdn.test/ada.png')
        ->and($crew?->teams[0]->members[0]->onDutyNow)->toBeTrue();

    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), CarbonImmutable::parse('2026-11-20 23:00', 'Europe/Berlin'))?->teams[0]->members[0]->onDutyNow)->toBeFalse();
});

it('hides when the module is off and busts the cache on release', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    $summary = staffingSummary();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', null, false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, staffingInput($team->id)));
    $userId = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $userId, 'display_name' => 'Ada', 'username' => 'ada', 'email' => 'a@x.test', 'listed' => true]);
    $assignment = app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $userId);
    $now = CarbonImmutable::parse('2026-11-20 19:00', 'Europe/Berlin');

    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now)?->teams[0]->members)->toHaveCount(1);

    app(ReleaseAssignment::class)->handle($assignment);
    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now))->toBeNull();

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('staffing'));
    app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $userId);
    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now))->toBeNull();
});

it('forgets the cached crew when a member changes their profile or avatar', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary);
    $userId = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $userId, 'display_name' => 'Ada', 'username' => 'ada', 'email' => 'a@x.test', 'listed' => true]);
    app(ClaimShiftRole::class)->handle($role, $userId);
    $now = CarbonImmutable::parse('2026-11-20 19:00', 'Europe/Berlin');

    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now)?->teams[0]->members[0]->avatarUrl)->toBeNull();

    event(new BrandMembershipProfileUpdated($userId, $brand->getKey(), 'https://cdn.test/ada.png', null, '2026-01-01T00:00:00+00:00', now()->toIso8601String()));
    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now)?->teams[0]->members[0]->avatarUrl)->toBe('https://cdn.test/ada.png');

    event(new UserProfileUpdated($userId, 'a@x.test', 'Ada', 'ada', null, null, [], 'internal', false, null, now()->toIso8601String()));
    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now))->toBeNull();
});

it('renders on the public landing page', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    $event = staffingPublishedEvent($brand);
    $summary = EventSummary::withoutBrandScope()->where('event_id', $event->getKey())->firstOrFail();
    $team = app(CreateTeam::class)->handle($summary, 'Entrance', 'front-of-house', false);
    $shift = app(PublishShift::class)->handle(app(CreateShift::class)->handle($summary, $team, ShiftInput::from([
        'teamId' => $team->id, 'title' => 'Door', 'startsAt' => $event->starts_at->setTimezone($summary->eventTimezone())->format('Y-m-d\TH:i:s'), 'endsAt' => $event->starts_at->addHours(4)->setTimezone($summary->eventTimezone())->format('Y-m-d\TH:i:s'),
        'roles' => [['name' => 'Scanner', 'admissionRole' => 'crew', 'requiredHeadcount' => 1]],
    ])));
    $userId = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $userId, 'display_name' => 'Ada', 'username' => 'ada', 'email' => 'a@x.test', 'listed' => true]);
    app(ClaimShiftRole::class)->handle($shift->shiftRoles()->firstOrFail(), $userId);

    $this->get("/events/{$event->slug}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('slots', fn ($slots) => collect($slots)->contains(
            fn (array $slot): bool => $slot['component'] === 'staffing/CrewSection' && ($slot['props']['crew']['teams'][0]['members'][0]['handle'] ?? null) === 'ada',
        )));
});

// Identity's erasure emits only `UserAnonymized`, never a profile update:
// Staffing's own GDPR handler scrubs the projection and drops the cached crew.
it('scrubs the profile, drops the memberships and forgets the cached crew on erasure', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('staffing', $brand);
    $summary = staffingSummary();
    $role = staffingPublishedRole($summary);
    $userId = (string) Str::ulid();
    StafferProfile::query()->create(['id' => $userId, 'display_name' => 'Ada', 'username' => 'ada', 'email' => 'a@x.test', 'listed' => true]);
    StafferMembership::query()->create(['user_id' => $userId, 'avatar_url' => 'https://cdn.test/ada.png']);
    $assignment = app(ClaimShiftRole::class)->handle($role, $userId);
    $now = CarbonImmutable::parse('2026-11-20 19:00', 'Europe/Berlin');

    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now)?->teams[0]->members[0]->handle)->toBe('ada');

    app(StaffingGdprHandler::class)->delete(SubjectRef::forUser($userId), DeletionMode::Anonymize);

    $profile = StafferProfile::query()->findOrFail($userId);
    expect(app(CrewSection::class)->forEvent($summary->event_id, $brand->getKey(), $now))->toBeNull()
        ->and($profile->listed)->toBeFalse()
        ->and($profile->username)->toBeNull()
        ->and($profile->display_name)->toBe('Deleted account')
        ->and($profile->email)->toBe('')
        ->and(StafferMembership::withoutBrandScope()->where('user_id', $userId)->exists())->toBeFalse()
        ->and(Assignment::withoutBrandScope()->whereKey($assignment->id)->exists())->toBeTrue();
});
