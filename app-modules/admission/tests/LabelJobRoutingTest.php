<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\ExpireAndPruneLabelJobs;
use Konventix\Admission\Actions\RequestLabelReprint;
use Konventix\Admission\Actions\RequestTestLabel;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Labels\LabelStationActor;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Label jobs (#655, D-BDG-01): created on a visitor's FIRST check-in, routed
 * to the checkpoint's station, else an event-wide one, else none; re-entries
 * create nothing; reprints, test labels, expiry and pruning.
 */
function labelCheckIn(array $scene, ?string $checkpointId = null, string $direction = 'in'): AdmissionCheckedIn
{
    $admission = $scene['admission'];
    $checkIn = CheckIn::factory()->create([
        'admission_id' => $admission->id,
        'checkpoint_id' => $checkpointId,
        'direction' => $direction,
        'result' => CheckInResult::Accepted,
    ]);

    $event = new AdmissionCheckedIn(
        checkInId: $checkIn->id,
        admissionId: $admission->id,
        registrationId: $admission->registration_id,
        eventId: $admission->event_id,
        brandId: $admission->brand_id,
        eventDayId: null,
        checkpointId: $checkpointId,
        direction: $direction,
        scannedAt: now()->toIso8601String(),
    );
    event($event);

    return $event;
}

it('queues one job for the station of the check-in\'s checkpoint', function (): void {
    $scene = labelStationScene($this->withBrand());
    $door = Checkpoint::factory()->forEvent($scene['eventId'])->create();
    $other = Checkpoint::factory()->forEvent($scene['eventId'])->create();
    $wide = $scene['station'];
    $atDoor = LabelStation::factory()->create(['event_id' => $scene['eventId'], 'checkpoint_id' => $door->id, 'created_at' => now()->subHour()]);
    LabelStation::factory()->create(['event_id' => $scene['eventId'], 'checkpoint_id' => $other->id]);

    labelCheckIn($scene, $door->id);

    $job = LabelJob::query()->sole();
    expect($job->label_station_id)->toBe($atDoor->id)
        ->and($job->kind)->toBe(LabelJobKind::First)
        ->and($job->status)->toBe(LabelJobStatus::Pending)
        ->and($job->admission_id)->toBe($scene['admission']->id)
        ->and($wide->id)->not->toBe($atDoor->id);
});

it('falls back to an event-wide station, taking the oldest enrolled', function (): void {
    $scene = labelStationScene($this->withBrand(), ['created_at' => now()->subDay()]);
    LabelStation::factory()->create(['event_id' => $scene['eventId'], 'created_at' => now()->subHour()]);
    $door = Checkpoint::factory()->forEvent($scene['eventId'])->create();

    labelCheckIn($scene, $door->id);

    expect(LabelJob::query()->sole()->label_station_id)->toBe($scene['station']->id);
});

it('skips revoked and expired stations and creates nothing without any', function (): void {
    $scene = labelStationScene($this->withBrand(), ['revoked_at' => now()]);
    LabelStation::factory()->expiresAt(now()->subMinute())->create(['event_id' => $scene['eventId']]);
    // Another event's station is no candidate either.
    LabelStation::factory()->create();

    labelCheckIn($scene);

    expect(LabelJob::query()->count())->toBe(0);
});

it('prints nothing at a door whose station is switched off, not even from an event-wide one', function (): void {
    $scene = labelStationScene($this->withBrand());
    $door = Checkpoint::factory()->forEvent($scene['eventId'])->create();
    LabelStation::factory()->create(['event_id' => $scene['eventId'], 'checkpoint_id' => $door->id, 'print_on_check_in' => false]);

    labelCheckIn($scene, $door->id);

    expect(LabelJob::query()->count())->toBe(0);
});

it('skips an event-wide station that is switched off', function (): void {
    $scene = labelStationScene($this->withBrand(), ['print_on_check_in' => false]);
    $second = LabelStation::factory()->create(['event_id' => $scene['eventId'], 'created_at' => now()->addMinute()]);

    labelCheckIn($scene);

    expect(LabelJob::query()->sole()->label_station_id)->toBe($second->id);
});

it('does not reach back when a station is switched on again', function (): void {
    $scene = labelStationScene($this->withBrand(), ['print_on_check_in' => false]);

    labelCheckIn($scene);
    $scene['station']->forceFill(['print_on_check_in' => true])->save();
    labelCheckIn($scene);

    expect(LabelJob::query()->count())->toBe(0);
});

it('creates nothing on a re-entry or for a check-out', function (): void {
    $scene = labelStationScene($this->withBrand());

    labelCheckIn($scene, null, 'out');
    expect(LabelJob::query()->count())->toBe(0);

    labelCheckIn($scene);
    labelCheckIn($scene, null, 'out');
    labelCheckIn($scene);

    expect(LabelJob::query()->count())->toBe(1);
});

it('does not queue a second first label once the first one printed, even when the visitor comes back', function (): void {
    $scene = labelStationScene($this->withBrand());
    labelCheckIn($scene);
    LabelJob::query()->update(['status' => LabelJobStatus::Printed]);

    CheckIn::query()->update(['cancelled_at' => now()]);
    labelCheckIn($scene);

    expect(LabelJob::query()->count())->toBe(1);
});

it('queues a label again when the first one expired unprinted and the check-in was cancelled', function (): void {
    $scene = labelStationScene($this->withBrand());
    labelCheckIn($scene);
    LabelJob::query()->update(['status' => LabelJobStatus::Expired]);

    CheckIn::query()->update(['cancelled_at' => now()]);
    labelCheckIn($scene);

    expect(LabelJob::query()->count())->toBe(2);
});

it('queues a reprint at a chosen station of the event', function (): void {
    $scene = labelStationScene($this->withBrand());
    $actor = Actor::system('admission:test');
    $dispatcher = app(ActionDispatcher::class)->as($actor);

    $job = $dispatcher->dispatch(RequestLabelReprint::class, $scene['admission'], $scene['station'], (string) Str::ulid());

    expect($job->kind)->toBe(LabelJobKind::Reprint)
        ->and($job->label_station_id)->toBe($scene['station']->id)
        ->and($job->admission_id)->toBe($scene['admission']->id);

    $foreign = LabelStation::factory()->create();
    expect(fn () => $dispatcher->dispatch(RequestLabelReprint::class, $scene['admission'], $foreign, (string) Str::ulid()))
        ->toThrow(ValidationException::class);

    $revoked = LabelStation::factory()->revoked()->create(['event_id' => $scene['eventId']]);
    expect(fn () => $dispatcher->dispatch(RequestLabelReprint::class, $scene['admission'], $revoked, (string) Str::ulid()))
        ->toThrow(ValidationException::class);
});

it('queues a test label with sample fields and no admission', function (): void {
    $scene = labelStationScene($this->withBrand());

    $job = app(ActionDispatcher::class)->as(Actor::system('admission:test'))
        ->dispatch(RequestTestLabel::class, $scene['station'], (string) Str::ulid());

    expect($job->kind)->toBe(LabelJobKind::Test)
        ->and($job->admission_id)->toBeNull()
        ->and($job->test_fields)->toHaveKeys(['username', 'name', 'seat', 'ticket_type', 'qr_url']);
});

it('expires open jobs after 30 minutes and prunes after 30 days', function (): void {
    $scene = labelStationScene($this->withBrand());
    $fresh = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'created_at' => now()->subMinutes(29)]);
    $stale = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'created_at' => now()->subMinutes(31)]);
    $fetched = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'status' => LabelJobStatus::Fetched, 'created_at' => now()->subMinutes(45)]);
    $printed = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'status' => LabelJobStatus::Printed, 'created_at' => now()->subDays(2)]);
    $old = LabelJob::factory()->create(['label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'status' => LabelJobStatus::Printed, 'created_at' => now()->subDays(31)]);

    $this->artisan('admission:expire-label-jobs')->assertSuccessful();

    expect($fresh->fresh()->status)->toBe(LabelJobStatus::Pending)
        ->and($stale->fresh()->status)->toBe(LabelJobStatus::Expired)
        ->and($stale->fresh()->expired_at)->not->toBeNull()
        ->and($fetched->fresh()->status)->toBe(LabelJobStatus::Expired)
        ->and($printed->fresh()->status)->toBe(LabelJobStatus::Printed)
        ->and(LabelJob::query()->whereKey($old->id)->exists())->toBeFalse();
});

it('only lets a system actor run the cleanup, and schedules it every minute', function (): void {
    $this->withBrand();

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system(LabelStationActor::NAME))->dispatch(ExpireAndPruneLabelJobs::class))->not->toThrow(Throwable::class);

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'admission:expire-label-jobs'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('* * * * *');
});
