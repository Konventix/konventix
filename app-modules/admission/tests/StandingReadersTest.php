<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventPresence;
use Konventix\Admission\Queries\TicketDetailQuery;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Admission\Support\OwedDoorChecks;
use Konventix\Identity\Models\User;
use Konventix\Registration\Events\RegistrationCancelled;

/**
 * Everything that asks "is this ticket in?" reads standing rows only (a
 * cancelled check-in never happened as far as presence, owed checks,
 * re-entry, refunds and holder changes are concerned).
 */
it('reads the latest direction from standing rows only', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create(['event_id' => $lane['eventId']]);

    cancelTestCheckIn($lane, $admission, '2026-10-16T10:00:00+00:00', 'in');
    cancelTestCheckIn($lane, $admission, '2026-10-16T10:05:00+00:00', 'out');
    $undone = cancelTestCheckIn($lane, $admission, '2026-10-16T10:10:00+00:00', 'in');

    expect(LatestAcceptedCheckIn::direction($admission->brand_id, $admission->id, null))->toBe('in');

    $undone->forceFill(['cancelled_at' => now()])->save();

    // Derivation: rows in 10:00, out 10:05, in 10:10 (cancelled) => the latest standing row is the out.
    expect(LatestAcceptedCheckIn::direction($admission->brand_id, $admission->id, null))->toBe('out');
});

it('owes a document check again when the check-in that answered it was cancelled', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create([
        'event_id' => $lane['eventId'],
        'entry_conditions' => [[
            'key' => 'student-id',
            'label' => 'Student ID',
            'verification' => OwedDoorChecks::VERIFICATION_DOCUMENT_AT_DOOR,
            'document_hint' => null,
        ]],
    ]);
    $checkIn = cancelTestCheckIn($lane, $admission, '2026-10-16T10:00:00+00:00', 'in', [
        'conditions_checked' => [['key' => 'student-id', 'outcome' => 'confirmed']],
    ]);

    expect(OwedDoorChecks::for($admission, null))->toBe([]);

    $checkIn->forceFill(['cancelled_at' => now()])->save();

    expect(array_column(OwedDoorChecks::for($admission->fresh(), null), 'key'))->toBe(['student-id']);
});

it('seeds no presence from a cancelled scan', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create(['event_id' => $lane['eventId'], 'holder_user_id' => ticketPerson()->id]);
    cancelTestCheckIn($lane, $admission, '2026-10-16T10:00:00+00:00', 'in', ['cancelled_at' => now()]);
    $control = Admission::factory()->create(['event_id' => $lane['eventId'], 'holder_user_id' => ticketPerson()->id]);
    cancelTestCheckIn($lane, $control, '2026-10-16T10:05:00+00:00');

    $this->artisan('admission:replay-presence', ['--event' => $lane['eventId'], '--seed' => true])
        ->expectsOutputToContain('Seeded 1 check-in(s) into presence.')
        ->assertSuccessful();

    // Derivation: of two scans only the control's still counts, so exactly one person is inside.
    expect(EventPresence::query()->count())->toBe(1)
        ->and(EventPresence::query()->where('user_id', $admission->holder_user_id)->exists())->toBeFalse();
});

it('lets the buyer take a ticket back once its only check-in was cancelled', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $buyer = User::factory()->create();
    $admission = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create([
        'event_id' => $lane['eventId'],
        'buyer_user_id' => $buyer->id,
    ]);
    cancelTestCheckIn($lane, $admission, '2026-10-16T10:00:00+00:00', 'in', ['cancelled_at' => now()]);

    // Derivation: a live check-in refuses ("already been used"); a cancelled one does not.
    $result = app(UnassignHolder::class)->handle($admission, UnassignHolder::ACTOR_MANAGER, $buyer->id, UnassignHolder::REASON_MANAGER);

    expect($result->holder_user_id)->toBeNull();
});

it('revokes the admission of a cancelled registration whose only check-in was undone', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $registrationId = (string) Str::ulid();
    $undone = Admission::factory()->forRegistration($registrationId)->create(['event_id' => $lane['eventId']]);
    $inside = Admission::factory()->forRegistration($registrationId)->create(['event_id' => $lane['eventId']]);
    cancelTestCheckIn($lane, $undone, '2026-10-16T10:00:00+00:00', 'in', ['cancelled_at' => now()]);
    cancelTestCheckIn($lane, $inside, '2026-10-16T10:00:00+00:00', 'in');
    Event::fake([AdmissionRevoked::class]);

    event(new RegistrationCancelled(
        registrationId: $registrationId,
        cancelledByUserId: null,
        reasonCode: 'payment_reversed',
        cancelledAt: now()->toIso8601String(),
    ));

    // Derivation: attendance keeps an admission; an undone entry is no attendance.
    expect($undone->refresh()->state)->toBe(AdmissionState::Revoked)
        ->and($inside->refresh()->state)->not->toBe(AdmissionState::Revoked);
});

it('leaves a cancelled answer out of the door checks and shows the cancellation in the history', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create([
        'event_id' => $lane['eventId'],
        'entry_conditions' => [[
            'key' => 'student-id',
            'label' => 'Student ID',
            'verification' => OwedDoorChecks::VERIFICATION_DOCUMENT_AT_DOOR,
            'document_hint' => null,
        ]],
    ]);
    cancelTestCheckIn($lane, $admission, '2026-10-16T10:00:00+00:00', 'in', [
        'conditions_checked' => [['key' => 'student-id', 'outcome' => 'confirmed']],
        'cancelled_at' => CarbonImmutable::parse('2026-10-16T10:02:00+00:00'),
        'cancelled_by_device_id' => $lane['device']->id,
    ]);
    cancelTestCheckIn($lane, $admission, '2026-10-16T10:10:00+00:00', 'in');

    $detail = app(TicketDetailQuery::class)->handle($admission->fresh(), now(), false);

    // Derivation: the only answer sits on the cancelled row, so `student-id` has no outcome.
    expect($detail->doorChecks[0]->outcome)->toBeNull()
        ->and($detail->history)->toHaveCount(2)
        ->and($detail->history[0]->cancelledAt)->not->toBeNull()
        ->and($detail->history[0]->cancelledByDeviceLabel)->toBe($lane['device']->label)
        ->and($detail->history[1]->cancelledAt)->toBeNull()
        ->and($detail->history[1]->cancelledByDeviceLabel)->toBeNull();
});

it('has no code that reads accepted check-ins without standing()', function (): void {
    // A guard, not a behaviour test, and per occurrence: the raw
    // `where('result', CheckInResult::Accepted)` pattern is forbidden
    // everywhere except the scope that defines "standing". A mention of
    // `standing()` elsewhere in the same file does not excuse it.
    $offenders = [];

    foreach (glob(base_path('app-modules/*/src/{,*/,*/*/}*.php'), GLOB_BRACE) ?: [] as $file) {
        if (str_ends_with($file, 'app-modules/admission/src/Models/CheckIn.php')) {
            continue;
        }

        if (preg_match('/where\(\s*[\'"](check_ins\.)?result[\'"]\s*,\s*CheckInResult::Accepted/', (string) file_get_contents($file)) === 1) {
            $offenders[] = str_replace(base_path().'/', '', $file);
        }
    }

    expect($offenders)->toBe([]);
});
