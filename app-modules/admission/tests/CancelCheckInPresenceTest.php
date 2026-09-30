<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event as EventBus;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CancelCheckIn;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\HubAccessEndReason;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\ParticipantAdmitted;
use Konventix\Admission\Events\ParticipantHubAccessEnded;
use Konventix\Admission\Events\ParticipantPresenceChanged;
use Konventix\Admission\Listeners\ProjectPresenceOnAdmissionCheckedIn;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EventPresence;

/**
 * Presence after an undo (entrance PWA design §5.4): the person's standing
 * falls back to their previous standing row, or to "outside" when there is
 * none. Fixtures follow EventPresenceProjectionTest: Friday 2026-10-16 ends
 * 03:00 Berlin, Saturday 2026-10-17 ends 02:00 Berlin.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->lane = entranceTestLane();
    $this->eventId = $this->lane['eventId'];
    ticketEventSummary($this->brand, $this->eventId, ['timezone' => 'Europe/Berlin']);
    EntranceEventProfile::factory()->create([
        'event_id' => $this->eventId,
        'reentry_policy' => ReentryPolicy::OncePerDay,
        'days' => [
            ['day_id' => (string) Str::ulid(), 'date' => '2026-10-16', 'sequence' => 1, 'label' => 'Freitag', 'day_ends_at' => '03:00'],
            ['day_id' => (string) Str::ulid(), 'date' => '2026-10-17', 'sequence' => 2, 'label' => 'Samstag', 'day_ends_at' => '02:00'],
        ],
    ]);
    $this->holder = ticketPerson();
    $this->admission = Admission::factory()->create(['event_id' => $this->eventId, 'holder_user_id' => $this->holder->id]);
});

/** A check-in row plus the presence projection of it, as a live scan does. */
function cancelPresenceScan(object $test, Admission $admission, string $at, string $direction = 'in')
{
    $row = cancelTestCheckIn($test->lane, $admission, $at, $direction);
    event(presenceScan($admission, $direction, $at));

    return $row;
}

function cancelPresenceRow(object $test): EventPresence
{
    return EventPresence::query()->where('user_id', $test->holder->id)->firstOrFail();
}

it('takes the person back outside when their only check-in is undone, and admits them again on the next scan', function (): void {
    $row = cancelPresenceScan($this, $this->admission, '2026-10-16T20:00:00+02:00');
    expect(cancelPresenceRow($this)->hub_access)->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:03:00', 'UTC'));
    EventBus::fake([ParticipantHubAccessEnded::class, ParticipantPresenceChanged::class, ParticipantAdmitted::class]);

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($row, '2026-10-16T20:02:00+02:00'));

    // Derivation: 20:00+02:00 = 18:00Z; undone at 20:02+02:00 = 18:02Z, inside five minutes; the only `in` row is gone.
    $presence = cancelPresenceRow($this);
    expect($presence->hub_access)->toBeFalse()
        ->and($presence->access_ended_reason)->toBe(HubAccessEndReason::Cancelled)
        ->and($presence->last_direction)->toBe('out')
        ->and($presence->announced_hub_access)->toBeFalse();
    EventBus::assertDispatched(ParticipantHubAccessEnded::class, fn (ParticipantHubAccessEnded $e): bool => $e->userId === $this->holder->id && $e->reason === 'cancelled');
    EventBus::assertDispatched(ParticipantPresenceChanged::class, fn (ParticipantPresenceChanged $e): bool => $e->direction === 'out');

    // The next honest scan opens the hub again.
    event(presenceScan($this->admission, 'in', '2026-10-16T20:10:00+02:00'));
    expect(cancelPresenceRow($this)->hub_access)->toBeTrue();
    EventBus::assertDispatched(ParticipantAdmitted::class);
});

it('falls back to the earlier admission of the same person when the later one is undone', function (): void {
    $crew = Admission::factory()->create(['event_id' => $this->eventId, 'holder_user_id' => $this->holder->id]);
    cancelPresenceScan($this, $this->admission, '2026-10-16T20:00:00+02:00');
    $later = cancelPresenceScan($this, $crew, '2026-10-16T20:30:00+02:00');
    expect(cancelPresenceRow($this)->admission_id)->toBe($crew->id);

    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:33:00', 'UTC'));
    EventBus::fake([ParticipantHubAccessEnded::class, ParticipantPresenceChanged::class]);

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($later, '2026-10-16T20:32:00+02:00'));

    // Derivation: the standing `in` rows are now only the 18:00Z one of the first admission.
    $presence = cancelPresenceRow($this);
    expect($presence->admission_id)->toBe($this->admission->id)
        ->and($presence->hub_access)->toBeTrue()
        ->and($presence->last_direction)->toBe('in')
        ->and($presence->last_check_in_at->utc()->format('Y-m-d H:i'))->toBe('2026-10-16 18:00')
        ->and($presence->first_admitted_at->utc()->format('Y-m-d H:i'))->toBe('2026-10-16 18:00');
    EventBus::assertNotDispatched(ParticipantHubAccessEnded::class);
    EventBus::assertNotDispatched(ParticipantPresenceChanged::class);
});

it('shows the guest as outside again when the re-entry after a check-out is undone', function (): void {
    cancelPresenceScan($this, $this->admission, '2026-10-16T20:00:00+02:00');
    cancelPresenceScan($this, $this->admission, '2026-10-16T20:30:00+02:00', 'out');
    $again = cancelPresenceScan($this, $this->admission, '2026-10-16T21:00:00+02:00');
    expect(cancelPresenceRow($this)->last_direction)->toBe('in');

    $this->travelTo(CarbonImmutable::parse('2026-10-16 19:02:00', 'UTC'));
    EventBus::fake([ParticipantPresenceChanged::class, ParticipantHubAccessEnded::class]);

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($again, '2026-10-16T21:01:00+02:00'));

    // Derivation: rows in 18:00Z, out 18:30Z, in 19:00Z (undone) => latest standing row is the out at 18:30Z; the 18:00Z `in` keeps the hub open.
    $presence = cancelPresenceRow($this);
    expect($presence->last_direction)->toBe('out')
        ->and($presence->last_check_in_at->utc()->format('H:i'))->toBe('18:30')
        ->and($presence->hub_access)->toBeTrue();
    EventBus::assertDispatched(ParticipantPresenceChanged::class, fn (ParticipantPresenceChanged $e): bool => $e->direction === 'out');
    EventBus::assertNotDispatched(ParticipantHubAccessEnded::class);
});

it('ends access with day_ended when the row that remains belongs to a day that is over', function (): void {
    cancelPresenceScan($this, $this->admission, '2026-10-16T20:00:00+02:00');
    $saturday = cancelPresenceScan($this, $this->admission, '2026-10-17T20:00:00+02:00');

    $this->travelTo(CarbonImmutable::parse('2026-10-17 18:03:00', 'UTC'));
    EventBus::fake([ParticipantHubAccessEnded::class]);

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($saturday, '2026-10-17T20:02:00+02:00'));

    // Derivation: what remains is Friday 18:00Z whose window closed Saturday 03:00 Berlin = 01:00Z, long before now (Saturday 18:03Z).
    $presence = cancelPresenceRow($this);
    expect($presence->hub_access)->toBeFalse()
        ->and($presence->access_ended_reason)->toBe(HubAccessEndReason::DayEnded)
        ->and($presence->last_direction)->toBe('in');
    EventBus::assertDispatched(ParticipantHubAccessEnded::class, fn (ParticipantHubAccessEnded $e): bool => $e->reason === 'day_ended');
});

it('does nothing for a holder without an account or without a presence row', function (): void {
    $unclaimed = Admission::factory()->create(['event_id' => $this->eventId, 'holder_user_id' => null]);
    $row = cancelTestCheckIn($this->lane, $unclaimed, '2026-10-16T20:00:00+02:00');
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:03:00', 'UTC'));

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($row, '2026-10-16T20:02:00+02:00'));

    expect(EventPresence::query()->count())->toBe(0);
});

it('does nothing for a holder with an account but no presence row', function (): void {
    $row = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T20:00:00+02:00');
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:03:00', 'UTC'));

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($row, '2026-10-16T20:02:00+02:00'));

    // Derivation: the scan never went through the projection, so there is no row to recompute.
    expect(EventPresence::query()->count())->toBe(0);
});

it('does not reopen access that ended for another reason', function (): void {
    $crew = Admission::factory()->create(['event_id' => $this->eventId, 'holder_user_id' => $this->holder->id]);
    cancelPresenceScan($this, $this->admission, '2026-10-16T20:00:00+02:00');
    $later = cancelPresenceScan($this, $crew, '2026-10-16T20:30:00+02:00');
    cancelPresenceRow($this)->forceFill(['hub_access' => false, 'access_ended_reason' => HubAccessEndReason::Concluded])->save();

    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:33:00', 'UTC'));
    EventBus::fake([ParticipantAdmitted::class, ParticipantHubAccessEnded::class]);

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($later, '2026-10-16T20:32:00+02:00'));

    // Derivation: the earlier ticket scan remains, but the row was concluded before the undo; nothing may flip it back.
    $presence = cancelPresenceRow($this);
    expect($presence->hub_access)->toBeFalse()
        ->and($presence->access_ended_reason)->toBe(HubAccessEndReason::Concluded)
        ->and($presence->admission_id)->toBe($this->admission->id);
    EventBus::assertNotDispatched(ParticipantAdmitted::class);
    EventBus::assertNotDispatched(ParticipantHubAccessEnded::class);
});

it('does not fall back to a revoked admission of the same person', function (): void {
    $crew = Admission::factory()->create(['event_id' => $this->eventId, 'holder_user_id' => $this->holder->id]);
    cancelPresenceScan($this, $this->admission, '2026-10-16T20:00:00+02:00');
    $later = cancelPresenceScan($this, $crew, '2026-10-16T20:30:00+02:00');
    $this->admission->forceFill(['state' => AdmissionState::Revoked])->save();

    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:33:00', 'UTC'));

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($later, '2026-10-16T20:32:00+02:00'));

    // Derivation: the only other standing `in` belongs to a revoked admission, so nothing valid is left: access ends as never admitted.
    $presence = cancelPresenceRow($this);
    expect($presence->hub_access)->toBeFalse()
        ->and($presence->access_ended_reason)->toBe(HubAccessEndReason::Cancelled)
        ->and($presence->admission_id)->toBe($crew->id);
});

it('does not admit from a delayed projection of a check-in that was already undone', function (): void {
    $row = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T20:00:00+02:00');
    $row->forceFill(['cancelled_at' => now()])->save();

    // The undo job ran first (no presence row, nothing to do); now the old projection arrives.
    app(ProjectPresenceOnAdmissionCheckedIn::class)->handle(new AdmissionCheckedIn(
        checkInId: $row->id,
        admissionId: $this->admission->id,
        registrationId: $this->admission->registration_id ?? (string) Str::ulid(),
        eventId: $this->eventId,
        brandId: $this->brand->id,
        eventDayId: null,
        checkpointId: null,
        direction: 'in',
        scannedAt: '2026-10-16T20:00:00+02:00',
    ));

    expect(EventPresence::query()->count())->toBe(0);
});
