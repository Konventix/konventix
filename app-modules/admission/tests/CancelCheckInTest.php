<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CancelCheckIn;
use Konventix\Admission\Actions\RecordCheckIn;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Support\OwedEventChecks;

/**
 * Undo at the door (entrance PWA design §5.4, D-ENT-06). Every test runs with
 * the server clock at 12:30 UTC, two and a half hours after the scans it
 * cancels, so a passing test proves the five minutes are judged on the device
 * timestamps and not on the server's clock.
 *
 * Helpers `cancelTestCheckIn()` and `cancelTestItem()` live in Helpers.php
 * (process-global, .ai/rules/tests.md).
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->lane = entranceTestLane();
    $this->admission = Admission::factory()->create([
        'event_id' => $this->lane['eventId'],
        'holder_user_id' => (string) Str::ulid(),
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-10-16 12:30:00', 'UTC'));
});

function cancelTestStanding(string $admissionId): int
{
    return CheckIn::withoutBrandScope()->where('admission_id', $admissionId)->standing()->count();
}

function cancelTestDeltaEntries(string $admissionId): int
{
    return EntranceDeltaEntry::withoutBrandScope()
        ->where('admission_id', $admissionId)
        ->where('kind', EntranceDeltaEntry::KIND_CHECK_IN_CANCELLED)
        ->count();
}

it('cancels the device\'s own accepted check-in, keeps the row and tells the other devices', function (): void {
    Event::fake([AdmissionCheckInCancelled::class]);
    $operator = (string) Str::ulid();
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    $item = cancelTestItem($checkIn, '2026-10-16T10:02:00+00:00', ['operator_user_id' => $operator, 'operator_label' => null]);

    $answer = app(CancelCheckIn::class)->handle($this->lane['device'], $item);

    // Derivation: 10:02 - 10:00 = 2 min <= 5 min; same device; accepted `in`.
    expect($answer)->toBe(['client_cancel_id' => $item['client_cancel_id'], 'result' => 'cancelled', 'reason' => null]);

    $fresh = $checkIn->fresh();
    expect($fresh->cancelled_at)->not->toBeNull()
        ->and($fresh->cancelled_by_device_id)->toBe($this->lane['device']->id)
        ->and($fresh->cancelled_by_operator_user_id)->toBe($operator)
        ->and($fresh->client_cancel_id)->toBe($item['client_cancel_id'])
        // The row stays and keeps its verdict: the audit trail is not rewritten.
        ->and($fresh->result)->toBe(CheckInResult::Accepted);

    // Derivation: the only `in` row is cancelled, so nothing stands and the
    // other devices are told exactly once.
    expect(cancelTestStanding($this->admission->id))->toBe(0)
        ->and(cancelTestDeltaEntries($this->admission->id))->toBe(1);

    Event::assertDispatchedTimes(AdmissionCheckInCancelled::class, 1);
    Event::assertDispatched(AdmissionCheckInCancelled::class, fn (AdmissionCheckInCancelled $e): bool => $e->checkInId === $checkIn->id
        && $e->admissionId === $this->admission->id
        && $e->deviceId === $this->lane['device']->id
        && $e->operatorUserId === $operator
        && $e->remainsCheckedIn === false);
});

it('cancel on one device leaves the other device\'s check-in standing', function (): void {
    $laneB = entranceTestLane($this->lane['eventId']);
    $a = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    $b = cancelTestCheckIn($laneB, $this->admission, '2026-10-16T10:01:00+00:00');

    // Device B cannot undo A's row.
    $refused = app(CancelCheckIn::class)->handle($laneB['device'], cancelTestItem($a, '2026-10-16T10:02:00+00:00'));
    expect($refused['result'])->toBe('refused')->and($refused['reason'])->toBe('other_device');

    $answer = app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($a, '2026-10-16T10:02:00+00:00'));
    expect($answer['result'])->toBe('cancelled');

    // Only A's own row is cancelled; B's row keeps the person inside.
    expect($a->fresh()->cancelled_at)->not->toBeNull();
    expect($b->fresh()->cancelled_at)->toBeNull();
    // Derivation: two `in` rows, one cancelled => 1 standing.
    expect(cancelTestStanding($this->admission->id))->toBe(1);
    // The person is still inside, so no device is told to forget the entry.
    expect(cancelTestDeltaEntries($this->admission->id))->toBe(0);

    // Once B's row goes as well, nothing stands and the feed says so.
    app(CancelCheckIn::class)->handle($laneB['device'], cancelTestItem($b, '2026-10-16T10:03:00+00:00'));
    expect(cancelTestStanding($this->admission->id))->toBe(0)
        ->and(cancelTestDeltaEntries($this->admission->id))->toBe(1);
});

it('judges the five minutes on the device timestamps, not on the server clock', function (string $requestedAt, string $result, ?string $reason): void {
    // Scan at 10:00:00 UTC; the server clock (12:30) is 2.5 hours later in every case.
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');

    $answer = app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($checkIn, $requestedAt));

    expect($answer['result'])->toBe($result)->and($answer['reason'])->toBe($reason);
})->with([
    'late sync, undone 4 min 59 s after the scan' => ['2026-10-16T10:04:59+00:00', 'cancelled', null],
    'exactly five minutes' => ['2026-10-16T10:05:00+00:00', 'cancelled', null],
    'manipulated requested_at, 5 min 1 s' => ['2026-10-16T10:05:01+00:00', 'refused', 'too_late'],
    'manipulated requested_at, an hour later' => ['2026-10-16T11:00:00+00:00', 'refused', 'too_late'],
    'instants compare across offsets (12:04+02:00 = 10:04Z)' => ['2026-10-16T12:04:00+02:00', 'cancelled', null],
    'device clock stepped back before the scan' => ['2026-10-16T09:59:30+00:00', 'cancelled', null],
]);

it('refuses what is not an undoable check-in, with the reason', function (): void {
    $action = app(CancelCheckIn::class);
    $device = $this->lane['device'];
    $at = '2026-10-16T10:02:00+00:00';

    // Unknown scan (a client that cancels a scan the server never saw).
    $unknown = cancelTestItem(CheckIn::factory()->make(['client_scan_id' => 'never-uploaded']), $at);
    expect($action->handle($device, $unknown)['reason'])->toBe('not_found');

    // A console row has no device.
    $console = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00', 'in', ['device_id' => null, 'actor_user_id' => (string) Str::ulid()]);
    expect($action->handle($device, cancelTestItem($console, $at))['reason'])->toBe('other_device');

    // A rejected scan and a check-out are not undoable.
    $rejected = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00', 'in', ['result' => CheckInResult::Rejected, 'reason_code' => CheckInRejectionReason::ReentryNotPermitted->value]);
    expect($action->handle($device, cancelTestItem($rejected, $at))['reason'])->toBe('not_accepted');
    $out = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00', 'out');
    expect($action->handle($device, cancelTestItem($out, $at))['reason'])->toBe('not_accepted');

    // Cancelled once, then again under another cancel id.
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    expect($action->handle($device, cancelTestItem($checkIn, $at))['result'])->toBe('cancelled');
    expect($action->handle($device, cancelTestItem($checkIn, $at))['reason'])->toBe('already_cancelled');
});

it('never crosses brands', function (): void {
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');

    $otherBrand = ticketOperatorBrand();
    $this->withBrand($otherBrand);
    $foreignLane = entranceTestLane();

    // Derivation: the lookup is scoped to the device's brand, so a scan id from
    // another brand is simply unknown.
    $answer = app(CancelCheckIn::class)->handle($foreignLane['device'], cancelTestItem($checkIn, '2026-10-16T10:02:00+00:00'));

    expect($answer['reason'])->toBe('not_found');
    expect($checkIn->fresh()->cancelled_at)->toBeNull();
});

it('is idempotent per client_cancel_id: a replay answers cancelled and writes nothing twice', function (): void {
    Event::fake([AdmissionCheckInCancelled::class]);
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    $item = cancelTestItem($checkIn, '2026-10-16T10:02:00+00:00');

    $first = app(CancelCheckIn::class)->handle($this->lane['device'], $item);
    $replay = app(CancelCheckIn::class)->handle($this->lane['device'], $item);

    expect($first['result'])->toBe('cancelled')->and($replay)->toBe($first);
    Event::assertDispatchedTimes(AdmissionCheckInCancelled::class, 1);
    expect(cancelTestDeltaEntries($this->admission->id))->toBe(1);

    // The same cancel id claimed for a different scan is not a replay.
    $other = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:30+00:00');
    $stolen = cancelTestItem($other, '2026-10-16T10:02:00+00:00', ['client_cancel_id' => $item['client_cancel_id']]);
    expect(app(CancelCheckIn::class)->handle($this->lane['device'], $stolen)['reason'])->toBe('not_found');
});

it('does not answer another device from a stored cancel: the replay is for the device that cancelled', function (): void {
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    $item = cancelTestItem($checkIn, '2026-10-16T10:02:00+00:00');
    expect(app(CancelCheckIn::class)->handle($this->lane['device'], $item)['result'])->toBe('cancelled');

    $otherLane = entranceTestLane($this->lane['eventId']);
    $answer = app(CancelCheckIn::class)->handle($otherLane['device'], $item);

    // Derivation: same brand, same scan id, same cancel id, but the stored row
    // was cancelled by the first device, so the second is refused as any
    // entry that is not its own (other_device), not told "cancelled".
    expect($answer)->toBe(['client_cancel_id' => $item['client_cancel_id'], 'result' => 'refused', 'reason' => 'other_device']);
});

it('answers cancelled to a retry of the same cancel id even after the row was cancelled meanwhile', function (): void {
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    $item = cancelTestItem($checkIn, '2026-10-16T10:02:00+00:00');

    // The true race: the first call commits between the retry's replay lookup
    // (which finds nothing) and its row lock. Stamp the row just before the
    // locking query runs, so only the post-lock re-check can answer correctly.
    $stamped = false;
    DB::beforeExecuting(function (string $query) use (&$stamped, $checkIn, $item): void {
        if ($stamped || ! str_contains(strtolower($query), 'for update')) {
            return;
        }

        $stamped = true;
        DB::table('check_ins')->where('id', $checkIn->id)->update([
            'cancelled_at' => now(),
            'client_cancel_id' => $item['client_cancel_id'],
            'cancelled_by_device_id' => $this->lane['device']->id,
        ]);
    });

    $answer = app(CancelCheckIn::class)->handle($this->lane['device'], $item);

    // Derivation: same cancel id, same scan => the original answer, not already_cancelled.
    expect($stamped)->toBeTrue()
        ->and($answer['result'])->toBe('cancelled')
        ->and($answer['reason'])->toBeNull();
});

it('owes a first_entry event check again after the first check-in was cancelled', function (): void {
    EntranceEventProfile::factory()->create([
        'event_id' => $this->lane['eventId'],
        'door_checks' => [
            ['key' => 'wristband', 'label' => 'Wristband', 'scope' => 'first_entry'],
            ['key' => 'bag', 'label' => 'Bag check', 'scope' => 'every_entry'],
        ],
    ]);
    $keys = fn (): array => array_map(
        fn ($check): string => $check->key,
        OwedEventChecks::for($this->brand->id, $this->lane['eventId'], $this->admission->id),
    );

    // Before any check-in both are owed.
    expect($keys())->toBe(['wristband', 'bag']);

    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    // Derivation: a standing `in` row exists, so the first_entry check is not owed again; every_entry always is.
    expect($keys())->toBe(['bag']);

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($checkIn, '2026-10-16T10:02:00+00:00'));

    // Derivation: the only `in` row is cancelled, so this is a first entry again.
    expect($keys())->toBe(['wristband', 'bag']);
});

it('lets a guest in again after the undo under a once-only policy', function (): void {
    EntranceEventProfile::factory()->policy(ReentryPolicy::OnceOnly)->create(['event_id' => $this->lane['eventId']]);
    $core = app(RecordCheckIn::class);
    $at = now();

    $first = $core->handle($this->admission, $this->lane['eventId'], 'scan-1', $at, $this->lane['checkpoint'], $this->lane['device']);
    $second = $core->handle($this->admission, $this->lane['eventId'], 'scan-2', $at->addMinute(), $this->lane['checkpoint'], $this->lane['device']);

    expect($first->result)->toBe(CheckInResult::Accepted)
        ->and($second->result)->toBe(CheckInResult::Rejected)
        ->and($second->reason_code)->toBe('reentry_not_permitted');

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($first, $at->addMinutes(2)->toIso8601String()));

    // Derivation: `acceptedDayIds` reads standing rows only; the cancelled entry is gone, so `once_only` admits again.
    $third = $core->handle($this->admission, $this->lane['eventId'], 'scan-3', $at->addMinutes(3), $this->lane['checkpoint'], $this->lane['device']);
    expect($third->result)->toBe(CheckInResult::Accepted);
});
