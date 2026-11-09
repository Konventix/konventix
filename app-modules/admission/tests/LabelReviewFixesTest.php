<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\CancelCheckIn;
use Konventix\Admission\Actions\DeleteCheckpoint;
use Konventix\Admission\Actions\QueueFirstLabel;
use Konventix\Admission\Actions\RequestLabelReprint;
use Konventix\Admission\Actions\RequestTestLabel;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Gdpr\AdmissionGdprHandler;
use Konventix\Admission\Labels\BadgeFieldSelection;
use Konventix\Admission\Labels\BadgeFieldsResolver;
use Konventix\Admission\Labels\LabelStationActor;
use Konventix\Admission\Listeners\ProjectPerson;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Models\Person;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The independent review of the label feature (#655, 0.38.1): the first-label
 * race, erasure, the QR and the Username switch, checkpoint deletion,
 * cancelled check-ins, console check-ins, fail/ack serialisation and the
 * hygiene items. One test per defect, each failing on the code before the fix.
 */
function reviewQueue(array $scene, CheckIn $checkIn, ?string $checkpointId = null): ?LabelJob
{
    $admission = $scene['admission'];

    return app(ActionDispatcher::class)->as(Actor::system(LabelStationActor::NAME))->dispatch(
        QueueFirstLabel::class,
        $admission->brand_id,
        $admission->event_id,
        $admission->id,
        $checkpointId,
        $checkIn->id,
    );
}

function reviewCheckIn(array $scene, array $attributes = []): CheckIn
{
    return CheckIn::factory()->create(array_merge([
        'admission_id' => $scene['admission']->id,
        'direction' => 'in',
        'result' => CheckInResult::Accepted,
    ], $attributes));
}

// 1. First-label race -------------------------------------------------------

it('queues exactly one label when two standing check-ins of an admission each see the other', function (): void {
    $scene = labelStationScene($this->withBrand());
    $a = reviewCheckIn($scene, ['scanned_at' => now()->subMinute()]);
    $b = reviewCheckIn($scene, ['scanned_at' => now()]);

    // Both workers run after both rows are committed.
    $fromB = reviewQueue($scene, $b);
    $fromA = reviewQueue($scene, $a);

    expect($fromB)->toBeNull()
        ->and($fromA)->not->toBeNull()
        ->and(LabelJob::query()->where('kind', LabelJobKind::First)->count())->toBe(1);
});

it('breaks a tie on the scan instant by the check-in id', function (): void {
    $scene = labelStationScene($this->withBrand());
    $at = now();
    $a = reviewCheckIn($scene, ['scanned_at' => $at]);
    $b = reviewCheckIn($scene, ['scanned_at' => $at]);
    [$low, $high] = $a->id < $b->id ? [$a, $b] : [$b, $a];

    expect(reviewQueue($scene, $high))->toBeNull()
        ->and(reviewQueue($scene, $low))->not->toBeNull()
        ->and(LabelJob::query()->count())->toBe(1);
});

it('lets the database refuse a second live first job and treats the violation as already queued', function (): void {
    $scene = labelStationScene($this->withBrand());
    $first = labelJobForReview($scene);

    // In a savepoint: PostgreSQL aborts the test's transaction on a violation.
    expect(fn () => DB::transaction(fn () => labelJobForReview($scene)))->toThrow(UniqueConstraintViolationException::class);

    // An expired or failed one, a reprint and a test label are no obstacle.
    $first->forceFill(['status' => LabelJobStatus::Expired])->save();
    labelJobForReview($scene);
    labelJobForReview($scene, ['kind' => LabelJobKind::Reprint]);
    labelJobForReview($scene, ['kind' => LabelJobKind::Reprint]);

    expect(LabelJob::query()->where('kind', LabelJobKind::First)->count())->toBe(2);
});

function labelJobForReview(array $scene, array $attributes = []): LabelJob
{
    return LabelJob::factory()->create(array_merge([
        'label_station_id' => $scene['station']->id,
        'event_id' => $scene['eventId'],
        'admission_id' => $scene['admission']->id,
        'kind' => LabelJobKind::First,
        'test_fields' => null,
    ], $attributes));
}

it('dedupes duplicate first jobs on migration, keeping the oldest', function (): void {
    $scene = labelStationScene($this->withBrand());
    $migration = require __DIR__.'/../database/migrations/2026_11_06_100000_add_live_first_label_unique_index_to_admission_label_jobs.php';
    $migration->down();
    // The per-medium index of #759 replaced the old one; take it out too, so
    // the duplicates the old migration cleans up can be written.
    DB::statement('DROP INDEX IF EXISTS admission_label_jobs_one_live_first_per_medium');

    $oldest = labelJobForReview($scene, ['created_at' => now()->subMinutes(10)]);
    $newer = labelJobForReview($scene, ['created_at' => now()->subMinutes(5)]);
    $expired = labelJobForReview($scene, ['status' => LabelJobStatus::Expired, 'created_at' => now()->subMinutes(20)]);

    $migration->up();

    expect(LabelJob::query()->whereKey($oldest->id)->exists())->toBeTrue()
        ->and(LabelJob::query()->whereKey($newer->id)->exists())->toBeFalse()
        ->and(LabelJob::query()->whereKey($expired->id)->exists())->toBeTrue();

    $migration->down();
    DB::statement("CREATE UNIQUE INDEX admission_label_jobs_one_live_first_per_medium ON admission_label_jobs (admission_id, medium) WHERE kind = 'first' AND status NOT IN ('expired', 'failed')");
});

// 2. Erased people ----------------------------------------------------------

it('scrubs the person read model on erasure and prints nothing personal for it afterwards', function (): void {
    $scene = labelStationScene($this->withBrand());
    $person = $scene['person'];
    BadgeSetting::query()->create([
        'admission_id' => $scene['admission']->id,
        'holder_user_id' => $person->id,
        'fields' => ['username' => true, 'name' => true, 'seat' => false, 'ticket_type' => true, 'social_handles' => true],
    ]);
    $job = labelJobForReview($scene);

    (new AdmissionGdprHandler)->delete(SubjectRef::forUser($person->id), DeletionMode::Anonymize);

    $row = Person::query()->findOrFail($person->id);
    expect($row->display_name)->not->toBe('Max Mustermann')
        ->and($row->username)->toBeNull()
        ->and($row->email)->not->toContain('example')
        ->and($row->social_links)->toBeNull();

    $fields = app(BadgeFieldsResolver::class)->forJob($job);
    expect($fields->name)->toBeNull()
        ->and($fields->username)->toBeNull()
        ->and($fields->socialHandles)->toBe([])
        ->and($fields->qrUrl)->toBeNull();

    // A replayed profile event does not bring the name back.
    app(ProjectPerson::class)->handle(new UserProfileUpdated(
        userId: $person->id,
        email: 'max@example.test',
        displayName: 'Max Mustermann',
        username: 'Frag0r',
        tagline: null,
        statusEmoji: null,
        socialLinks: ['discord' => 'frag0r'],
        visibility: 'internal',
        listedInAttendees: false,
        locale: null,
        updatedAt: now()->toIso8601String(),
    ));
    expect(Person::query()->findOrFail($person->id)->display_name)->not->toBe('Max Mustermann');
});

it('also treats the tombstone Identity writes as erased when the resolver reads it', function (): void {
    $scene = labelStationScene($this->withBrand());
    Person::query()->whereKey($scene['person']->id)->update([
        'display_name' => 'Deleted account',
        'username' => 'deleted-'.strtolower($scene['person']->id),
        'email' => 'anonymized-'.$scene['person']->id.'@invalid',
    ]);

    $fields = app(BadgeFieldsResolver::class)->resolve($scene['admission']);

    expect($fields->name)->toBeNull()->and($fields->username)->toBeNull()->and($fields->qrUrl)->toBeNull();
});

// 3. QR follows the Username switch ----------------------------------------

it('has no QR when the holder switched the username off', function (): void {
    $scene = labelStationScene($this->withBrand());
    BadgeSetting::query()->create([
        'admission_id' => $scene['admission']->id,
        'holder_user_id' => $scene['person']->id,
        'fields' => ['username' => false, 'name' => true, 'seat' => false, 'ticket_type' => false, 'social_handles' => false],
    ]);

    $fields = app(BadgeFieldsResolver::class)->resolve($scene['admission']);

    expect($fields->qrUrl)->toBeNull()
        ->and($fields->toArray())->not->toHaveKey('qr_url');
    expect(app(BadgeFieldsResolver::class)->resolve($scene['admission'], BadgeFieldSelection::defaults())->qrUrl)->toEndWith('/u/Frag0r');
});

// 4. Deleting a checkpoint with label stations ------------------------------

it('refuses to delete a checkpoint that has label stations', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $station = LabelStation::factory()->create(['event_id' => $eventId, 'checkpoint_id' => $door->id]);

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('admission:test'))->dispatch(DeleteCheckpoint::class, $door))
        ->toThrow(ValidationException::class, 'label stations');
    expect(Checkpoint::withoutBrandScope()->whereKey($door->id)->exists())->toBeTrue()
        ->and($station->fresh()->checkpoint_id)->toBe($door->id);

    $station->forceFill(['revoked_at' => now()])->save();
    app(ActionDispatcher::class)->as(Actor::system('admission:test'))->dispatch(DeleteCheckpoint::class, $door);
    expect(Checkpoint::withoutBrandScope()->whereKey($door->id)->exists())->toBeFalse();
});

// 5. Cancelled check-ins ----------------------------------------------------

it('queues nothing for a check-in that is no longer standing', function (): void {
    $scene = labelStationScene($this->withBrand());
    $cancelled = reviewCheckIn($scene, ['cancelled_at' => now()]);

    expect(reviewQueue($scene, $cancelled))->toBeNull()
        ->and(LabelJob::query()->count())->toBe(0);
});

it('expires the pending first label when the check-in is cancelled and prints on the next check-in', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $station = LabelStation::factory()->create(['event_id' => $lane['eventId']]);
    $admission = Admission::factory()->create(['event_id' => $lane['eventId'], 'holder_user_id' => (string) Str::ulid()]);
    $scene = ['admission' => $admission, 'station' => $station, 'eventId' => $lane['eventId']];
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');
    $this->travelTo($at->addMinute());

    $scan = cancelTestCheckIn($lane, $admission, $at->toIso8601String());
    event(new AdmissionCheckedIn(
        checkInId: $scan->id, admissionId: $admission->id, registrationId: $admission->registration_id, eventId: $admission->event_id,
        brandId: $admission->brand_id, eventDayId: null, checkpointId: $lane['checkpoint']->id, direction: 'in', scannedAt: $at->toIso8601String(),
    ));
    $job = LabelJob::query()->sole();
    expect($job->status)->toBe(LabelJobStatus::Pending);

    $answer = app(CancelCheckIn::class)->handle($lane['device'], cancelTestItem($scan, $at->addMinute()->toIso8601String()));
    expect($answer['result'])->toBe('cancelled')
        ->and($job->fresh()->status)->toBe(LabelJobStatus::Expired)
        ->and($job->fresh()->expired_at)->not->toBeNull();

    $again = cancelTestCheckIn($lane, $admission, $at->addMinutes(2)->toIso8601String());
    expect(reviewQueue($scene, $again))->not->toBeNull()
        ->and(LabelJob::query()->where('status', LabelJobStatus::Pending)->count())->toBe(1);
});

it('leaves a printed or fetched first label alone when the check-in is cancelled', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $station = LabelStation::factory()->create(['event_id' => $lane['eventId']]);
    $admission = Admission::factory()->create(['event_id' => $lane['eventId'], 'holder_user_id' => (string) Str::ulid()]);
    $at = CarbonImmutable::parse('2026-10-16 10:00:00', 'UTC');
    $this->travelTo($at->addMinute());
    $scan = cancelTestCheckIn($lane, $admission, $at->toIso8601String());
    $job = LabelJob::factory()->create(['label_station_id' => $station->id, 'event_id' => $lane['eventId'], 'admission_id' => $admission->id, 'kind' => LabelJobKind::First, 'status' => LabelJobStatus::Fetched, 'test_fields' => null]);

    app(CancelCheckIn::class)->handle($lane['device'], cancelTestItem($scan, $at->addMinute()->toIso8601String()));

    expect($job->fresh()->status)->toBe(LabelJobStatus::Fetched);
});

it('does not let an expired or failed first job stop the next check-in, but a printed one does', function (): void {
    $scene = labelStationScene($this->withBrand());
    $old = labelJobForReview($scene, ['status' => LabelJobStatus::Failed]);

    expect(reviewQueue($scene, reviewCheckIn($scene)))->not->toBeNull();

    LabelJob::query()->whereKey($old->id)->delete();
    LabelJob::query()->update(['status' => LabelJobStatus::Printed]);
    $other = reviewCheckIn($scene, ['scanned_at' => now()->subHour()]);

    expect(reviewQueue($scene, $other))->toBeNull();
});

// 6. Console check-ins ------------------------------------------------------

it('sends a console check-in to a door-bound printer when no printer is event-wide', function (): void {
    $scene = labelStationScene($this->withBrand(), ['revoked_at' => now()]);
    $console = Checkpoint::factory()->forEvent($scene['eventId'])->create(['kind' => CheckpointKind::Console]);
    $door = Checkpoint::factory()->forEvent($scene['eventId'])->create();
    $off = LabelStation::factory()->create(['event_id' => $scene['eventId'], 'checkpoint_id' => $door->id, 'print_on_check_in' => false, 'created_at' => now()->subDay()]);
    $busy = LabelStation::factory()->create(['event_id' => $scene['eventId'], 'checkpoint_id' => $door->id, 'created_at' => now()->subHour()]);
    $online = LabelStation::factory()->create(['event_id' => $scene['eventId'], 'checkpoint_id' => $door->id, 'last_seen_at' => now()]);

    $job = reviewQueue($scene, reviewCheckIn($scene, ['checkpoint_id' => $console->id]), $console->id);

    expect($job?->label_station_id)->toBe($online->id)
        ->and([$off->id, $busy->id])->not->toContain($job?->label_station_id);
});

it('prefers an event-wide printer for a console check-in and never a switched-off one', function (): void {
    $scene = labelStationScene($this->withBrand(), ['print_on_check_in' => false, 'created_at' => now()->subDay()]);
    $console = Checkpoint::factory()->forEvent($scene['eventId'])->create(['kind' => CheckpointKind::Console]);
    $door = Checkpoint::factory()->forEvent($scene['eventId'])->create();
    $atDoor = LabelStation::factory()->create(['event_id' => $scene['eventId'], 'checkpoint_id' => $door->id, 'last_seen_at' => now()]);

    // The only event-wide printer is reprint-only: the door printer gets it.
    expect(reviewQueue($scene, reviewCheckIn($scene, ['checkpoint_id' => $console->id]), $console->id)?->label_station_id)->toBe($atDoor->id);

    LabelJob::query()->delete();
    $wide = LabelStation::factory()->create(['event_id' => $scene['eventId'], 'created_at' => now()->subHour()]);

    expect(reviewQueue($scene, reviewCheckIn($scene, ['checkpoint_id' => $console->id, 'scanned_at' => now()->subYear()]), $console->id)?->label_station_id)->toBe($wide->id);
});

it('prints nothing for a console check-in when every printer has the switch off', function (): void {
    $scene = labelStationScene($this->withBrand(), ['print_on_check_in' => false]);
    $console = Checkpoint::factory()->forEvent($scene['eventId'])->create(['kind' => CheckpointKind::Console]);

    expect(reviewQueue($scene, reviewCheckIn($scene, ['checkpoint_id' => $console->id]), $console->id))->toBeNull();
});

// 7. Fail and ack -----------------------------------------------------------

it('lets a late ack of an expired first job win over the label queued in its place', function (): void {
    $scene = labelStationScene($this->withBrand());
    $old = labelJobForReview($scene, ['status' => LabelJobStatus::Expired]);
    $new = labelJobForReview($scene);

    $this->postJson("/api/label-station/jobs/{$old->id}/ack", [], labelStationHeaders($scene['token']))->assertNoContent();

    expect($old->fresh()->status)->toBe(LabelJobStatus::Printed)
        ->and($new->fresh()->status)->toBe(LabelJobStatus::Expired);
});

// 8. Hygiene ------------------------------------------------------------------

it('audits a reprint and a test label with the acting user', function (): void {
    $brand = $this->withBrand();
    $scene = labelStationScene($brand);
    $user = (string) Str::ulid();
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('admission:test'));

    $reprint = $dispatcher->dispatch(RequestLabelReprint::class, $scene['admission'], $scene['station'], $user);
    $test = $dispatcher->dispatch(RequestTestLabel::class, $scene['station'], $user);

    $entries = AuditLogEntry::query()->where('action', 'like', 'admission.label-station.%')->get()->keyBy('action');

    expect($entries->keys()->sort()->values()->all())->toBe(['admission.label-station.reprint-requested', 'admission.label-station.test-requested'])
        ->and($entries['admission.label-station.reprint-requested']->subject_id)->toBe($scene['admission']->id)
        ->and($entries['admission.label-station.reprint-requested']->actor_user_id)->toBe($user)
        ->and($entries['admission.label-station.reprint-requested']->context['job_id'])->toBe($reprint->id)
        ->and($entries['admission.label-station.test-requested']->subject_id)->toBe($scene['station']->id)
        ->and($entries['admission.label-station.test-requested']->actor_user_id)->toBe($user)
        ->and($entries['admission.label-station.test-requested']->context['job_id'])->toBe($test->id);
});

it('refuses a reprint for a ticket that is not issued or assigned', function (): void {
    $scene = labelStationScene($this->withBrand());
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('admission:test'));

    foreach ([AdmissionState::Revoked, AdmissionState::Expired] as $state) {
        $scene['admission']->forceFill(['state' => $state])->save();

        expect(fn () => $dispatcher->dispatch(RequestLabelReprint::class, $scene['admission']->fresh(), $scene['station'], (string) Str::ulid()))
            ->toThrow(ValidationException::class);
    }

    expect(LabelJob::query()->count())->toBe(0);
});

it('moves badge settings only for the tickets that actually moved on a merge', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $moving = Admission::factory()->create(['holder_user_id' => $closed]);
    $crew = Admission::factory()->create(['holder_user_id' => $closed, 'registration_id' => null]);
    $keep = fn (Admission $admission) => BadgeSetting::query()->create([
        'admission_id' => $admission->id, 'holder_user_id' => $closed,
        'fields' => ['username' => true, 'name' => false, 'seat' => true, 'ticket_type' => true, 'social_handles' => false],
    ]);
    $movingSetting = $keep($moving);
    $crewSetting = $keep($crew);
    // A ticket whose holder moved on earlier, with a stale setting of the closed account.
    $stale = Admission::factory()->create(['holder_user_id' => (string) Str::ulid()]);
    $staleSetting = $keep($stale);

    identityMergeDispatch($survivor, $closed);

    expect($movingSetting->fresh()->holder_user_id)->toBe($survivor)
        ->and($crewSetting->fresh()->holder_user_id)->toBe($survivor)
        ->and($staleSetting->fresh()->holder_user_id)->toBe($closed)
        ->and($stale->fresh()->holder_user_id)->not->toBe($survivor);
});

it('throttles the live preview of the badge label', function (): void {
    $scene = labelStationScene($this->withBrand());
    $holder = User::factory()->create();
    Person::query()->updateOrCreate(['id' => $holder->id], ['display_name' => 'H', 'username' => 'h', 'email' => $holder->email]);
    $scene['admission']->forceFill(['holder_user_id' => $holder->id])->save();
    $url = '/my/tickets/'.$scene['admission']->id.'/badge-label.png';

    foreach (range(1, 60) as $_) {
        $this->actingAs($holder)->get($url)->assertOk();
    }

    $this->actingAs($holder)->get($url)->assertStatus(429);
});
