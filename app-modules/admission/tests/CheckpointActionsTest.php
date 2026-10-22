<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\DeleteCheckpoint;
use Konventix\Admission\Actions\SaveCheckpoint;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventStation;

/**
 * Door checkpoints from the console (entrance PWA design §4.3): create and
 * rename doors, delete only an unused one, never touch the console
 * checkpoint. Local helpers are prefixed `checkpointActions*`.
 */
function checkpointActionsFailure(Closure $run): ValidationException
{
    try {
        $run();
    } catch (ValidationException $failure) {
        return $failure;
    }

    throw new RuntimeException('Expected a ValidationException.');
}

it('creates a door checkpoint for the event with the brand forced from the caller', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);

    $created = app(SaveCheckpoint::class)->handle($summary, null, '  North gate ');

    expect($created->name)->toBe('North gate')
        ->and($created->kind)->toBe(CheckpointKind::Door)
        ->and($created->event_id)->toBe($eventId)
        ->and($created->brand_id)->toBe($brand->id);
});

it('renames a door and refuses a name another door of the event already has', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, (string) Str::ulid());
    $save = app(SaveCheckpoint::class);
    $north = $save->handle($summary, null, 'North gate');
    $save->handle($summary, null, 'South gate');

    $renamed = $save->handle($summary, $north, 'Main gate');
    // Renaming to its own name is not a duplicate.
    $same = $save->handle($summary, $renamed, 'Main gate');
    $clash = checkpointActionsFailure(fn () => $save->handle($summary, $renamed, 'south GATE'));

    // Derivation: the clash compares case-insensitively against the other door.
    expect($same->name)->toBe('Main gate')
        ->and($clash->errors())->toHaveKey('name')
        ->and($renamed->fresh()->name)->toBe('Main gate');
});

it('makes a new door a pickup point only when asked, and a rename keeps what it has unless told', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, (string) Str::ulid());
    $save = app(SaveCheckpoint::class);

    $plain = $save->handle($summary, null, 'North gate');
    $infopoint = $save->handle($summary, null, 'Infopoint', true);
    $renamed = $save->handle($summary, $infopoint, 'Info desk');

    expect($plain->hands_over_pickups)->toBeFalse()
        ->and($renamed->fresh()->hands_over_pickups)->toBeTrue()
        ->and($save->handle($summary, $renamed, 'Info desk', false)->fresh()->hands_over_pickups)->toBeFalse()
        // The console checkpoint is never a pickup point, whatever its column says.
        ->and(Checkpoint::factory()->forEvent($summary->event_id)->create(['kind' => CheckpointKind::Console, 'hands_over_pickups' => true])->handsOverPickups())->toBeFalse();
});

it('lets two events use the same door name, and refuses a duplicate on create', function (): void {
    $brand = $this->withBrand();
    $eventA = ticketEventSummary($brand, (string) Str::ulid(), ['slug' => 'event-a']);
    $eventB = ticketEventSummary($brand, (string) Str::ulid(), ['slug' => 'event-b']);
    $save = app(SaveCheckpoint::class);

    $save->handle($eventA, null, 'Haupteingang');
    $save->handle($eventB, null, 'Haupteingang');
    $clash = checkpointActionsFailure(fn () => $save->handle($eventA, null, 'haupteingang'));

    expect($clash->errors())->toHaveKey('name')
        ->and(Checkpoint::withoutBrandScope()->doors()->count())->toBe(2);
});

it('refuses to rename the console checkpoint or a checkpoint of another event', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $console = Checkpoint::factory()->forEvent($eventId)->create(['kind' => CheckpointKind::Console]);
    $foreign = Checkpoint::factory()->forEvent((string) Str::ulid())->create();
    $save = app(SaveCheckpoint::class);

    expect(checkpointActionsFailure(fn () => $save->handle($summary, $console, 'Renamed'))->errors())->toHaveKey('checkpoint')
        ->and(checkpointActionsFailure(fn () => $save->handle($summary, $foreign, 'Renamed'))->errors())->toHaveKey('checkpoint');
});

it('deletes a door that has no devices and no check-ins', function (): void {
    $this->withBrand();
    $door = Checkpoint::factory()->create();

    app(DeleteCheckpoint::class)->handle($door);

    expect(Checkpoint::withoutBrandScope()->whereKey($door->id)->exists())->toBeFalse();
});

it('refuses to delete a door with a device, a door with a check-in, and the console checkpoint', function (): void {
    $this->withBrand();
    $withDevice = Checkpoint::factory()->create();
    EntranceDevice::factory()->create(['checkpoint_id' => $withDevice->id]);
    $withCheckIn = Checkpoint::factory()->create();
    CheckIn::factory()->create(['checkpoint_id' => $withCheckIn->id]);
    $console = Checkpoint::factory()->create(['kind' => CheckpointKind::Console]);
    $delete = app(DeleteCheckpoint::class);

    foreach ([$withDevice, $withCheckIn, $console] as $checkpoint) {
        expect(checkpointActionsFailure(fn () => $delete->handle($checkpoint))->errors())->toHaveKey('checkpoint');
    }

    // Derivation: three refusals, so all three rows are still there.
    expect(Checkpoint::withoutBrandScope()->count())->toBe(3);
});

/**
 * D-ADM-09 (#620): a door may name the station of its event's plan it stands
 * at, from Admission's own read model. Local helpers are prefixed
 * `checkpointStation*`.
 */
function checkpointStationOf(string $eventId, array $state = []): EventStation
{
    return EventStation::factory()->forEvent($eventId)->state($state)->create();
}

it('binds a door to a station of its event, and clears it with null', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $station = checkpointStationOf($eventId);
    $save = app(SaveCheckpoint::class);

    $door = $save->handle($summary, null, 'North gate', null, $station->id);
    expect($door->fresh()->station_id)->toBe($station->id);

    // A rename that sends the door's whole form keeps it; null clears it.
    $save->handle($summary, $door, 'Main gate', null, $station->id);
    expect($door->fresh()->station_id)->toBe($station->id);

    $save->handle($summary, $door, 'Main gate', null, null);
    expect($door->fresh()->station_id)->toBeNull();
});

it('lets two doors share a station, and a door has only one', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $desk = checkpointStationOf($eventId, ['name' => 'Desk']);
    $gate = checkpointStationOf($eventId, ['name' => 'Gate']);
    $save = app(SaveCheckpoint::class);

    $laneOne = $save->handle($summary, null, 'Lane 1', null, $desk->id);
    $laneTwo = $save->handle($summary, null, 'Lane 2', null, $desk->id);
    $save->handle($summary, $laneTwo, 'Lane 2', null, $gate->id);

    expect($laneOne->fresh()->station_id)->toBe($desk->id)
        ->and($laneTwo->fresh()->station_id)->toBe($gate->id);
});

it('refuses a station that is not the event\'s own, not on its plan, or unknown', function (string $case): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $station = match ($case) {
        'another event' => checkpointStationOf((string) Str::ulid()),
        'another brand' => tap(checkpointStationOf($eventId), fn (EventStation $row) => $row->forceFill(['brand_id' => ticketOperatorBrand()->id])->save()),
        'withdrawn' => checkpointStationOf($eventId, ['published' => false]),
        'switched off' => checkpointStationOf($eventId, ['active' => false]),
        'removed' => checkpointStationOf($eventId, ['removed' => true]),
        'unknown' => EventStation::factory()->forEvent($eventId)->make(),
    };
    $save = app(SaveCheckpoint::class);
    $existing = $save->handle($summary, null, 'Existing');

    // Creating and renaming are refused alike, and nothing is written.
    $created = checkpointActionsFailure(fn () => $save->handle($summary, null, 'North gate', null, $station->id));
    $renamed = checkpointActionsFailure(fn () => $save->handle($summary, $existing, 'Existing', null, $station->id));

    expect($created->errors())->toHaveKey('stationId')
        ->and($renamed->errors())->toHaveKey('stationId')
        ->and(Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->count())->toBe(1)
        ->and($existing->fresh()->station_id)->toBeNull();
})->with(['another event', 'another brand', 'withdrawn', 'switched off', 'removed', 'unknown']);

it('never gives the console checkpoint a station', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $station = checkpointStationOf($eventId);
    $console = Checkpoint::factory()->forEvent($eventId)->create(['kind' => CheckpointKind::Console]);

    $failure = checkpointActionsFailure(fn () => app(SaveCheckpoint::class)->handle($summary, $console, 'Console', null, $station->id));

    expect($failure->errors())->toHaveKey('checkpoint')
        ->and($console->fresh()->station_id)->toBeNull();
});

it('keeps a binding whose station left the plan, through a rename, but accepts no other gone station', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $station = checkpointStationOf($eventId);
    $save = app(SaveCheckpoint::class);
    $door = $save->handle($summary, null, 'North gate', null, $station->id);

    $station->forceFill(['published' => false])->save();
    $other = checkpointStationOf($eventId, ['removed' => true]);

    // The unchanged binding is not "chosen" again, so the rename goes through ...
    $renamed = $save->handle($summary, $door, 'Main gate', null, $station->id);
    // ... while choosing a gone station is refused.
    $refused = checkpointActionsFailure(fn () => $save->handle($summary, $door, 'Main gate', null, $other->id));

    expect($renamed->fresh()->station_id)->toBe($station->id)
        ->and($renamed->fresh()->name)->toBe('Main gate')
        ->and($refused->errors())->toHaveKey('stationId');
});

it('leaves the pickup switch alone when a door is bound to a pickup station (I-CK1)', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $pickup = checkpointStationOf($eventId, ['type' => 'pickup']);
    $save = app(SaveCheckpoint::class);

    $plain = $save->handle($summary, null, 'Infopoint', null, $pickup->id);
    $handing = $save->handle($summary, null, 'Info desk', true, $pickup->id);
    $unbound = $save->handle($summary, $handing, 'Info desk', null, null);

    // Derivation: binding sets no switch; a door that hands over keeps doing so
    // when the station is taken away.
    expect($plain->fresh()->hands_over_pickups)->toBeFalse()
        ->and($plain->fresh()->handsOverPickups())->toBeFalse()
        ->and($handing->fresh()->hands_over_pickups)->toBeTrue()
        ->and($unbound->fresh()->hands_over_pickups)->toBeTrue()
        ->and($unbound->fresh()->station_id)->toBeNull();
});
