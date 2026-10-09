<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Actions\RecordCheckIn;
use Konventix\Admission\Audience\AdmissionEventAttendance;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Platform\Audience\EventAttendance;
use Konventix\Platform\Models\Brand;

/**
 * Platform's `EventAttendance` (coupons spec §5, D-CPN-06 "was checked in
 * at event X"), answered from the check-in records: a standing (accepted,
 * not cancelled) entry scan on an admission the person holds for the
 * event. Not `admission_event_presence` — that projection forgets a person
 * when hub access ends, and attendance is for good.
 *
 * Helper names prefixed `eventAttendance*` (.ai/rules/tests.md).
 */
function eventAttendanceTicket(string $eventId, string $holderUserId): Admission
{
    return Admission::factory()->assigned($holderUserId)->create(['event_id' => $eventId]);
}

function eventAttendanceScan(Admission $admission, array $overrides = []): CheckIn
{
    return CheckIn::factory()->create([
        'admission_id' => $admission->id,
        'registration_id' => $admission->registration_id,
        ...$overrides,
    ]);
}

it('binds Platform\'s EventAttendance to the check-in records', function (): void {
    expect(app(EventAttendance::class))->toBeInstanceOf(AdmissionEventAttendance::class);
});

it('counts a standing entry scan on the person\'s own ticket for the event, and nothing wider', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $guest = (string) Str::ulid();
    eventAttendanceScan(eventAttendanceTicket($eventId, $guest));

    $attendance = app(EventAttendance::class);

    expect($attendance->attended($guest, $eventId))->toBeTrue()
        ->and($attendance->attended($guest, (string) Str::ulid()))->toBeFalse()
        ->and($attendance->attended((string) Str::ulid(), $eventId))->toBeFalse();
});

it('does not count a ticket nobody scanned, a refused scan, a cancelled scan or an exit alone', function (array $scan): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $guest = (string) Str::ulid();
    $ticket = eventAttendanceTicket($eventId, $guest);

    if ($scan !== []) {
        eventAttendanceScan($ticket, $scan);
    }

    expect(app(EventAttendance::class)->attended($guest, $eventId))->toBeFalse();
})->with([
    'no scan' => [[]],
    'refused at the door' => [['result' => CheckInResult::Rejected, 'reason_code' => 'revoked']],
    'cancelled afterwards' => [['cancelled_at' => '2026-10-01 12:00:00']],
    'only an exit' => [['direction' => 'out']],
]);

it('keeps the attendance after the ticket is revoked, and answers outside the brand context', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $guest = (string) Str::ulid();
    $ticket = eventAttendanceTicket($eventId, $guest);
    eventAttendanceScan($ticket);
    $ticket->forceFill(['state' => AdmissionState::Revoked])->save();

    $this->withBrand(Brand::factory()->create());

    expect(app(EventAttendance::class)->attended($guest, $eventId))->toBeTrue();
});

it('keeps the attendance with the person who was scanned when the ticket changes hands afterwards (#443)', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $scanned = (string) Str::ulid();
    $newHolder = (string) Str::ulid();
    $ticket = eventAttendanceTicket($eventId, $scanned);

    $checkIn = app(RecordCheckIn::class)->handle($ticket, $eventId, 'door-1', now());
    expect($checkIn->fresh()->holder_user_id)->toBe($scanned);

    $ticket->forceFill(['holder_user_id' => $newHolder])->save();

    $attendance = app(EventAttendance::class);

    expect($attendance->attended($scanned, $eventId))->toBeTrue()
        ->and($attendance->attended($newHolder, $eventId))->toBeFalse();
});

it('falls back to the current holder for a scan nobody held at the time', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();
    $guest = (string) Str::ulid();
    $ticket = Admission::factory()->create(['event_id' => $eventId]);
    eventAttendanceScan($ticket);
    $ticket->forceFill(['holder_user_id' => $guest])->save();

    expect(app(EventAttendance::class)->attended($guest, $eventId))->toBeTrue();
});
