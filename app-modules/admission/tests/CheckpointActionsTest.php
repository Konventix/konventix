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
