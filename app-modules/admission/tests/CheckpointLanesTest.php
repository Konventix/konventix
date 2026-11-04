<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\AssignDeviceLane;
use Konventix\Admission\Actions\CreateEntranceDevice;
use Konventix\Admission\Actions\CreateLabelStation;
use Konventix\Admission\Actions\DeleteCheckpoint;
use Konventix\Admission\Actions\DeleteCheckpointLane;
use Konventix\Admission\Actions\PlaceLabelStation;
use Konventix\Admission\Actions\SaveCheckpointLane;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * Lanes of a checkpoint (#655, D-BDG-13): the console CRUD on the Checkpoints
 * tab, assigning scanners and label stations to a lane, and the two rules the
 * Actions enforce: a station with a lane carries the lane's checkpoint, and a
 * device's lane belongs to its checkpoint. Every brand-owned row exists before
 * the first admin-host request (.ai/rules/tests.md).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

it('adds, renames and deletes a lane, refusing a duplicate name in the same checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $other = Checkpoint::factory()->forEvent($eventId)->create();
    [$operator, $admin] = entranceConsole($brand);
    $base = entranceConsoleUrl($operator, $eventId, "checkpoints/{$door->id}/lanes");

    $this->actingAs($admin)->post($base, ['name' => 'Spur 1'])->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($admin)->post($base, ['name' => 'Spur 2'])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post($base, ['name' => ' spur 1 '])->assertSessionHasErrors('name');
    // The same name at another checkpoint is fine.
    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "checkpoints/{$other->id}/lanes"), ['name' => 'Spur 1'])->assertSessionHasNoErrors();

    $lanes = CheckpointLane::withoutBrandScope()->where('checkpoint_id', $door->id)->orderBy('sort_order')->get();
    expect($lanes->pluck('name')->all())->toBe(['Spur 1', 'Spur 2'])
        ->and($lanes[0]->sort_order)->toBeLessThan($lanes[1]->sort_order);

    $this->actingAs($admin)->put("{$base}/{$lanes[0]->id}", ['name' => 'Nord'])->assertSessionHasNoErrors();
    $this->actingAs($admin)->put("{$base}/{$lanes[1]->id}", ['name' => 'nord'])->assertSessionHasErrors('name');
    $this->actingAs($admin)->delete("{$base}/{$lanes[1]->id}")->assertRedirect();

    expect($lanes[0]->fresh()->name)->toBe('Nord')
        ->and(CheckpointLane::withoutBrandScope()->where('checkpoint_id', $door->id)->count())->toBe(1);
});

it('releases the scanners and printers of a deleted lane back to the checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id]);
    $device = EntranceDevice::factory()->create(['checkpoint_id' => $door->id, 'lane_id' => $lane->id]);
    $station = LabelStation::factory()->create(['event_id' => $eventId, 'checkpoint_id' => $door->id, 'lane_id' => $lane->id]);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)->delete(entranceConsoleUrl($operator, $eventId, "checkpoints/{$door->id}/lanes/{$lane->id}"))->assertRedirect();

    // Derivation: the lane is gone; the rows stay, now on the checkpoint as a whole.
    expect(CheckpointLane::withoutBrandScope()->count())->toBe(0)
        ->and($device->fresh()->lane_id)->toBeNull()
        ->and($device->fresh()->checkpoint_id)->toBe($door->id)
        ->and($station->fresh()->lane_id)->toBeNull()
        ->and($station->fresh()->checkpoint_id)->toBe($door->id);
});

it('takes the lanes with a deleted checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    CheckpointLane::factory()->count(2)->create(['checkpoint_id' => $door->id]);
    [$operator, $admin] = entranceConsole($brand);
    admissionConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(DeleteCheckpoint::class, $door);

    expect(CheckpointLane::withoutBrandScope()->count())->toBe(0);
});

it('answers 404 for another event\'s checkpoint or lane and for a lane under the wrong checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherEventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $sibling = Checkpoint::factory()->forEvent($eventId)->create();
    $foreignDoor = Checkpoint::factory()->forEvent($otherEventId)->create();
    $console = Checkpoint::factory()->forEvent($eventId)->create(['kind' => CheckpointKind::Console]);
    $foreignLane = CheckpointLane::factory()->create(['checkpoint_id' => $foreignDoor->id]);
    $siblingLane = CheckpointLane::factory()->create(['checkpoint_id' => $sibling->id]);
    [$operator, $admin] = entranceConsole($brand);
    $url = fn (string $path): string => entranceConsoleUrl($operator, $eventId, "checkpoints/{$path}");

    $this->actingAs($admin)->post($url("{$foreignDoor->id}/lanes"), ['name' => 'X'])->assertNotFound();
    $this->actingAs($admin)->post($url("{$console->id}/lanes"), ['name' => 'X'])->assertNotFound();
    $this->actingAs($admin)->put($url("{$foreignDoor->id}/lanes/{$foreignLane->id}"), ['name' => 'X'])->assertNotFound();
    $this->actingAs($admin)->put($url("{$door->id}/lanes/{$siblingLane->id}"), ['name' => 'X'])->assertNotFound();
    $this->actingAs($admin)->delete($url("{$door->id}/lanes/{$foreignLane->id}"))->assertNotFound();
    $this->actingAs($admin)->delete($url("{$door->id}/lanes/{$siblingLane->id}"))->assertNotFound();

    expect(CheckpointLane::withoutBrandScope()->count())->toBe(2)
        ->and($siblingLane->fresh()->name)->not->toBe('X');
});

it('refuses lanes without manage-checkpoints', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id]);
    $device = EntranceDevice::factory()->create(['checkpoint_id' => $door->id]);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    [$operator] = entranceConsole($brand);
    [, $nobody] = entranceConsole($brand, ['platform.access-admin']);
    $url = fn (string $path): string => entranceConsoleUrl($operator, $eventId, $path);

    $this->actingAs($nobody)->post($url("checkpoints/{$door->id}/lanes"), ['name' => 'X'])->assertForbidden();
    $this->actingAs($nobody)->put($url("checkpoints/{$door->id}/lanes/{$lane->id}"), ['name' => 'X'])->assertForbidden();
    $this->actingAs($nobody)->delete($url("checkpoints/{$door->id}/lanes/{$lane->id}"))->assertForbidden();
    $this->actingAs($nobody)->post($url("devices/{$device->id}/lane"), ['laneId' => $lane->id])->assertForbidden();
    $this->actingAs($nobody)->post($url("label-stations/{$station->id}/place"), ['laneId' => $lane->id])->assertForbidden();

    expect(CheckpointLane::withoutBrandScope()->count())->toBe(1)
        ->and($device->fresh()->lane_id)->toBeNull()
        ->and($station->fresh()->lane_id)->toBeNull();
});

it('denies the lane Actions to people without the capability, audited', function (): void {
    $this->withBrand();
    $door = Checkpoint::factory()->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id]);
    $device = EntranceDevice::factory()->create(['checkpoint_id' => $door->id]);

    admissionAssertDenied(SaveCheckpointLane::class, $door, null, 'X');
    admissionAssertDenied(DeleteCheckpointLane::class, $lane);
    admissionAssertDenied(AssignDeviceLane::class, $device, $lane->id);

    expect(CheckpointLane::withoutBrandScope()->count())->toBe(1)
        ->and($device->fresh()->lane_id)->toBeNull();
});

it('refuses lanes on the console checkpoint', function (): void {
    $this->withBrand();
    $console = Checkpoint::factory()->create(['kind' => CheckpointKind::Console]);

    expect(fn () => app(SaveCheckpointLane::class)->handle($console, null, 'X'))->toThrow(ValidationException::class);
});

it('shows lanes on the Checkpoints tab with how many scanners and printers stand on them', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id, 'name' => 'Spur 1']);
    EntranceDevice::factory()->count(2)->create(['checkpoint_id' => $door->id, 'lane_id' => $lane->id]);
    LabelStation::factory()->create(['event_id' => $eventId, 'checkpoint_id' => $door->id, 'lane_id' => $lane->id]);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'checkpoints'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkpoints.0.lanes.0.name', 'Spur 1')
            ->where('checkpoints.0.lanes.0.deviceCount', 2)
            ->where('checkpoints.0.lanes.0.stationCount', 1));
});

it('enrols a device on a lane of its checkpoint and refuses another checkpoint\'s or event\'s lane', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherEventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $sibling = Checkpoint::factory()->forEvent($eventId)->create();
    $foreign = Checkpoint::factory()->forEvent($otherEventId)->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id]);
    $siblingLane = CheckpointLane::factory()->create(['checkpoint_id' => $sibling->id]);
    $foreignLane = CheckpointLane::factory()->create(['checkpoint_id' => $foreign->id]);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'devices');
    $body = ['label' => 'Scanner', 'checkpointId' => $door->id, 'expiresAt' => '2026-10-17T06:00:00+00:00'];

    $this->actingAs($admin)->post($url, $body + ['laneId' => $siblingLane->id])->assertSessionHasErrors('laneId');
    $this->actingAs($admin)->post($url, $body + ['laneId' => $foreignLane->id])->assertSessionHasErrors('laneId');
    expect(EntranceDevice::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($admin)->post($url, $body + ['laneId' => $lane->id])->assertSessionHasNoErrors();

    expect(EntranceDevice::withoutBrandScope()->sole()->lane_id)->toBe($lane->id);
});

it('changes and clears the lane of an existing device, offering only its checkpoint\'s lanes', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherEventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $sibling = Checkpoint::factory()->forEvent($eventId)->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id, 'name' => 'Spur 1']);
    $siblingLane = CheckpointLane::factory()->create(['checkpoint_id' => $sibling->id]);
    $device = EntranceDevice::factory()->create(['checkpoint_id' => $door->id]);
    $peer = EntranceDevice::factory()->create(['checkpoint_id' => $door->id]);
    $foreignDevice = EntranceDevice::factory()->create(['checkpoint_id' => Checkpoint::factory()->forEvent($otherEventId)->create()->id]);
    [$operator, $admin] = entranceConsole($brand);
    $url = fn (EntranceDevice $d): string => entranceConsoleUrl($operator, $eventId, "devices/{$d->id}/lane");

    $this->actingAs($admin)->post($url($device), ['laneId' => $lane->id])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post($url($peer), ['laneId' => $lane->id])->assertSessionHasNoErrors();
    expect($device->fresh()->lane_id)->toBe($lane->id)->and($peer->fresh()->lane_id)->toBe($lane->id);

    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId, 'devices'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('devices', fn ($rows) => collect($rows)->contains(fn ($row) => $row['laneName'] === 'Spur 1' && $row['laneId'] === $lane->id))
            ->has('lanes', 2));

    $this->actingAs($admin)->post($url($device), ['laneId' => $siblingLane->id])->assertSessionHasErrors('laneId');
    $this->actingAs($admin)->post($url($foreignDevice), ['laneId' => $lane->id])->assertNotFound();
    expect($device->fresh()->lane_id)->toBe($lane->id);

    $this->actingAs($admin)->post($url($device), ['laneId' => null])->assertSessionHasNoErrors();
    expect($device->fresh()->lane_id)->toBeNull()->and($peer->fresh()->lane_id)->toBe($lane->id);
});

it('places a label station on the event, a checkpoint or a lane, a lane implying its checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $sibling = Checkpoint::factory()->forEvent($eventId)->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id, 'name' => 'Spur 1']);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, "label-stations/{$station->id}/place");

    $this->actingAs($admin)->post($url, ['laneId' => $lane->id])->assertSessionHasNoErrors();
    expect($station->fresh()->lane_id)->toBe($lane->id)->and($station->fresh()->checkpoint_id)->toBe($door->id);

    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId, 'label-stations'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('stations.0.laneName', 'Spur 1')
            ->where('stations.0.checkpointId', $door->id)
            ->has('lanes', 1));

    $this->actingAs($admin)->post($url, ['checkpointId' => $door->id])->assertSessionHasNoErrors();
    expect($station->fresh()->lane_id)->toBeNull()->and($station->fresh()->checkpoint_id)->toBe($door->id);

    $this->actingAs($admin)->post($url, [])->assertSessionHasNoErrors();
    expect($station->fresh()->lane_id)->toBeNull()->and($station->fresh()->checkpoint_id)->toBeNull();

    // A lane and a different checkpoint contradict each other.
    $this->actingAs($admin)->post($url, ['checkpointId' => $sibling->id, 'laneId' => $lane->id])->assertSessionHasErrors('laneId');
    expect($station->fresh()->checkpoint_id)->toBeNull();
});

it('refuses to place a station on another event\'s lane or checkpoint, and 404s for another event\'s station', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherEventId] = attendeeFixture($brand);
    $foreign = Checkpoint::factory()->forEvent($otherEventId)->create();
    $foreignLane = CheckpointLane::factory()->create(['checkpoint_id' => $foreign->id]);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    $foreignStation = LabelStation::factory()->create(['event_id' => $otherEventId]);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, "label-stations/{$station->id}/place");

    $this->actingAs($admin)->post($url, ['laneId' => $foreignLane->id])->assertSessionHasErrors('laneId');
    $this->actingAs($admin)->post($url, ['checkpointId' => $foreign->id])->assertSessionHasErrors('checkpointId');
    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "label-stations/{$foreignStation->id}/place"), [])->assertNotFound();

    expect($station->fresh()->checkpoint_id)->toBeNull()->and($station->fresh()->lane_id)->toBeNull();
});

it('enrols a station on a lane, filling in the lane\'s checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id]);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'label-stations');

    $this->actingAs($admin)
        ->post($url, ['label' => 'Spur-Drucker', 'laneId' => $lane->id, 'rotate' => 90, 'expiresAt' => '2026-10-17T06:00:00+00:00'])
        ->assertSessionHasNoErrors();

    $station = LabelStation::withoutBrandScope()->sole();
    expect($station->lane_id)->toBe($lane->id)->and($station->checkpoint_id)->toBe($door->id);
});

it('keeps the two rules in the Actions themselves', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, $eventId = (string) Str::ulid());
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    $sibling = Checkpoint::factory()->forEvent($eventId)->create();
    $lane = CheckpointLane::factory()->create(['checkpoint_id' => $door->id]);
    $siblingLane = CheckpointLane::factory()->create(['checkpoint_id' => $sibling->id]);
    $device = EntranceDevice::factory()->create(['checkpoint_id' => $door->id]);
    $station = LabelStation::factory()->create(['event_id' => $eventId]);
    [$operator, $admin] = entranceConsole($brand);
    admissionConsoleSignIn($operator, $admin);

    $create = fn () => app(CreateEntranceDevice::class)->handle($summary, 'T', $door->id, now()->addDay(), (string) $admin->getKey(), $siblingLane->id);
    $assign = fn () => app(AssignDeviceLane::class)->handle($device, $siblingLane->id);
    $placeMismatch = fn () => app(PlaceLabelStation::class)->handle($summary, $station, $sibling->id, $lane->id);
    $enrol = fn () => app(CreateLabelStation::class)->handle($summary, 'S', $sibling->id, 90, now()->addDay(), (string) $admin->getKey(), $lane->id);

    expect($create)->toThrow(ValidationException::class)
        ->and($assign)->toThrow(ValidationException::class)
        ->and($placeMismatch)->toThrow(ValidationException::class)
        ->and($enrol)->toThrow(ValidationException::class);
});
