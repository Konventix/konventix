<?php

declare(strict_types=1);

use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Models\Brand;

/**
 * Where a first label goes (#655, D-BDG-01, D-BDG-12, D-BDG-13): the scanner's
 * lane, then the checkpoint's stations for all lanes, then its lane stations,
 * then the event-wide ones. Sets are never failed over, except from an
 * offline lane printer to an online all-lanes one.
 */

/**
 * A scene with a door that has two lanes and a scanner on the first.
 *
 * @return array<string, mixed>
 */
function laneScene(Brand $brand): array
{
    $scene = labelStationScene($brand);
    // The scene's own station is event-wide; most tests want it out of the way.
    $scene['station']->forceFill(['revoked_at' => now()])->save();
    $door = Checkpoint::factory()->forEvent($scene['eventId'])->create();
    $one = CheckpointLane::factory()->create(['checkpoint_id' => $door->id, 'name' => 'Spur 1']);
    $two = CheckpointLane::factory()->create(['checkpoint_id' => $door->id, 'name' => 'Spur 2']);
    $device = EntranceDevice::factory()->create(['checkpoint_id' => $door->id, 'lane_id' => $one->id]);

    return $scene + ['door' => $door, 'one' => $one, 'two' => $two, 'device' => $device];
}

/** A station that asked for work a few seconds ago. */
function onlineStation(string $eventId, array $attributes = []): LabelStation
{
    return LabelStation::factory()->create(['event_id' => $eventId, 'last_seen_at' => now()->subSeconds(5)] + $attributes);
}

function laneCheckIn(array $scene, ?EntranceDevice $device, ?string $checkpointId): void
{
    $admission = $scene['admission'];
    $checkIn = CheckIn::factory()->create([
        'admission_id' => $admission->id,
        'checkpoint_id' => $checkpointId,
        'device_id' => $device?->id,
        'direction' => 'in',
        'result' => CheckInResult::Accepted,
    ]);

    event(new AdmissionCheckedIn(
        checkInId: $checkIn->id,
        admissionId: $admission->id,
        registrationId: $admission->registration_id,
        eventId: $admission->event_id,
        brandId: $admission->brand_id,
        eventDayId: null,
        checkpointId: $checkpointId,
        direction: 'in',
        scannedAt: now()->toIso8601String(),
    ));
}

function jobStation(): ?string
{
    return LabelJob::query()->first()?->label_station_id;
}

it('prefers the lane printer over the checkpoint\'s', function (): void {
    $s = laneScene($this->withBrand());
    onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'created_at' => now()->subDay()]);
    $lane = onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'lane_id' => $s['one']->id]);

    laneCheckIn($s, $s['device'], $s['door']->id);

    expect(jobStation())->toBe($lane->id);
});

it('takes the least busy printer on the lane, the oldest on a tie', function (): void {
    $s = laneScene($this->withBrand());
    $old = onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'lane_id' => $s['one']->id, 'created_at' => now()->subDay()]);
    $new = onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'lane_id' => $s['one']->id, 'created_at' => now()->subHour()]);

    laneCheckIn($s, $s['device'], $s['door']->id);
    expect(jobStation())->toBe($old->id);

    // Another visitor: the old one now has a pending job, the new one is free.
    $admission = ticketAdmissionFor($s['eventId'], ticketPerson(['display_name' => 'Erika']));
    laneCheckIn(['admission' => $admission], $s['device'], $s['door']->id);

    expect(LabelJob::query()->where('admission_id', $admission->id)->sole()->label_station_id)->toBe($new->id);
});

it('falls from an offline lane printer to an online printer for all lanes', function (): void {
    $s = laneScene($this->withBrand());
    LabelStation::factory()->create(['event_id' => $s['eventId'], 'checkpoint_id' => $s['door']->id, 'lane_id' => $s['one']->id, 'last_seen_at' => now()->subMinutes(5)]);
    $wide = onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id]);

    laneCheckIn($s, $s['device'], $s['door']->id);

    expect(jobStation())->toBe($wide->id);
});

it('holds the label at the lane\'s least busy printer when nothing is online, never at another lane\'s', function (): void {
    $s = laneScene($this->withBrand());
    $mine = LabelStation::factory()->create(['event_id' => $s['eventId'], 'checkpoint_id' => $s['door']->id, 'lane_id' => $s['one']->id, 'last_seen_at' => null]);
    LabelStation::factory()->create(['event_id' => $s['eventId'], 'checkpoint_id' => $s['door']->id, 'lane_id' => $s['two']->id, 'last_seen_at' => now()->subSeconds(2)]);
    // Online elsewhere, and online event-wide: neither takes it.
    onlineStation($s['eventId']);

    laneCheckIn($s, $s['device'], $s['door']->id);

    expect(jobStation())->toBe($mine->id);
});

it('does not use an all-lanes printer that is offline or switched off when the lane printer is offline', function (): void {
    $s = laneScene($this->withBrand());
    $lane = LabelStation::factory()->create(['event_id' => $s['eventId'], 'checkpoint_id' => $s['door']->id, 'lane_id' => $s['one']->id]);
    onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'print_on_check_in' => false]);
    LabelStation::factory()->create(['event_id' => $s['eventId'], 'checkpoint_id' => $s['door']->id, 'last_seen_at' => now()->subHour()]);

    laneCheckIn($s, $s['device'], $s['door']->id);

    expect(jobStation())->toBe($lane->id);
});

it('prints nothing when every printer on the lane is switched off, whatever else is online', function (): void {
    $s = laneScene($this->withBrand());
    LabelStation::factory()->create(['event_id' => $s['eventId'], 'checkpoint_id' => $s['door']->id, 'lane_id' => $s['one']->id, 'print_on_check_in' => false]);
    onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id]);

    laneCheckIn($s, $s['device'], $s['door']->id);

    expect(LabelJob::query()->count())->toBe(0);
});

it('prints nothing when every printer for all lanes is switched off, and when every lane printer is', function (): void {
    $s = laneScene($this->withBrand());
    onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'print_on_check_in' => false]);
    onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'lane_id' => $s['two']->id]);
    onlineStation($s['eventId']);

    // A scanner on a lane without a printer: the all-lanes set decides, and it is off.
    laneCheckIn($s, $s['device'], $s['door']->id);
    expect(LabelJob::query()->count())->toBe(0);

    LabelStation::query()->where('checkpoint_id', $s['door']->id)->whereNull('lane_id')->delete();
    LabelStation::query()->where('lane_id', $s['two']->id)->update(['print_on_check_in' => false]);
    $admission = ticketAdmissionFor($s['eventId'], ticketPerson(['display_name' => 'Erika']));
    laneCheckIn(['admission' => $admission], null, $s['door']->id);

    expect(LabelJob::query()->count())->toBe(0);
});

it('sends a scanner on a lane without a printer to the checkpoint\'s all-lanes printer', function (): void {
    $s = laneScene($this->withBrand());
    onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'lane_id' => $s['two']->id]);
    $wide = onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id]);

    laneCheckIn($s, $s['device'], $s['door']->id);

    expect(jobStation())->toBe($wide->id);
});

it('sends a console check-in or an unassigned scanner to the all-lanes printer, then to the lane printers', function (): void {
    $s = laneScene($this->withBrand());
    $unassigned = EntranceDevice::factory()->create(['checkpoint_id' => $s['door']->id]);
    $laneOne = onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'lane_id' => $s['one']->id, 'created_at' => now()->subDay()]);
    onlineStation($s['eventId']);

    // Only lane printers at the location: a console check-in reaches the oldest of them.
    laneCheckIn($s, null, $s['door']->id);
    expect(jobStation())->toBe($laneOne->id);

    LabelJob::query()->delete();
    $wide = onlineStation($s['eventId'], ['checkpoint_id' => $s['door']->id, 'created_at' => now()->subHour()]);
    $admission = ticketAdmissionFor($s['eventId'], ticketPerson(['display_name' => 'Erika']));
    laneCheckIn(['admission' => $admission], $unassigned, $s['door']->id);

    expect(LabelJob::query()->sole()->label_station_id)->toBe($wide->id);
});

it('uses event-wide printers only when the location has no printers at all', function (): void {
    $s = laneScene($this->withBrand());
    $eventWide = onlineStation($s['eventId']);
    $otherDoor = Checkpoint::factory()->forEvent($s['eventId'])->create();
    onlineStation($s['eventId'], ['checkpoint_id' => $otherDoor->id]);

    laneCheckIn($s, $s['device'], $s['door']->id);
    expect(jobStation())->toBe($eventWide->id);

    // A revoked printer at the door does not count as one.
    LabelJob::query()->delete();
    LabelStation::factory()->revoked()->create(['event_id' => $s['eventId'], 'checkpoint_id' => $s['door']->id]);
    $admission = ticketAdmissionFor($s['eventId'], ticketPerson(['display_name' => 'Erika']));
    laneCheckIn(['admission' => $admission], $s['device'], $s['door']->id);
    expect(LabelJob::query()->sole()->label_station_id)->toBe($eventWide->id);
});

it('queues nothing when the location has printers that are all revoked and there are no event-wide ones', function (): void {
    $s = laneScene($this->withBrand());

    laneCheckIn($s, $s['device'], $s['door']->id);

    expect(LabelJob::query()->count())->toBe(0);
});

it('holds a label at a never-seen station when nothing is online', function (): void {
    $s = laneScene($this->withBrand());
    $never = LabelStation::factory()->create(['event_id' => $s['eventId'], 'checkpoint_id' => $s['door']->id]);

    laneCheckIn($s, null, $s['door']->id);

    expect(jobStation())->toBe($never->id)
        ->and($never->isOnlineAt(now()))->toBeFalse();
});

it('calls a station online for sixty seconds after it last asked', function (): void {
    $this->travelTo(now()->startOfSecond());
    $station = LabelStation::factory()->make(['last_seen_at' => now()->subSeconds(LabelStation::ONLINE_WITHIN_SECONDS)]);
    $stale = LabelStation::factory()->make(['last_seen_at' => now()->subSeconds(LabelStation::ONLINE_WITHIN_SECONDS + 1)]);

    expect($station->isOnlineAt(now()))->toBeTrue()
        ->and($stale->isOnlineAt(now()))->toBeFalse()
        ->and(LabelStation::factory()->make(['last_seen_at' => null])->isOnlineAt(now()))->toBeFalse();
});
