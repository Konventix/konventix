<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\StationType;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventStation;

/**
 * The Checkpoints tab (entrance PWA design §4.3): create and rename doors,
 * delete only an unused one, never list or touch the console checkpoint.
 * A changed page needs `npm run build && npm run build:ssr` first.
 */
it('lists the event\'s doors with device and check-in counts, and never the console checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $north = Checkpoint::factory()->forEvent($eventId)->create(['name' => 'North gate']);
    $south = Checkpoint::factory()->forEvent($eventId)->create(['name' => 'South gate']);
    Checkpoint::factory()->forEvent($eventId)->create(['name' => 'Console', 'kind' => CheckpointKind::Console]);
    Checkpoint::factory()->forEvent((string) Str::ulid())->create(['name' => 'Other event']);
    EntranceDevice::factory()->count(2)->create(['checkpoint_id' => $north->id]);
    CheckIn::factory()->count(3)->create(['checkpoint_id' => $north->id]);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'checkpoints'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/entrance/Checkpoints')
            ->where('tabs.current', 'checkpoints')
            ->has('checkpoints', 2)
            // Derivation: ordered by name; North has 2 devices and 3 check-ins,
            // so it cannot be deleted; South has none and can.
            ->where('checkpoints.0.name', 'North gate')
            ->where('checkpoints.0.deviceCount', 2)
            ->where('checkpoints.0.checkInCount', 3)
            ->where('checkpoints.0.deletable', false)
            ->where('checkpoints.0.handsOverPickups', false)
            ->where('checkpoints.0.stationId', null)
            ->where('checkpoints.0.station', null)
            ->where('checkpoints.0.pickupHint', null)
            ->where('checkpoints.1.id', $south->id)
            ->where('checkpoints.1.deletable', true));
});

it('creates and renames a door and refuses a duplicate name', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'checkpoints');

    $this->actingAs($admin)->post($url, ['name' => 'North gate'])->assertSessionHasNoErrors();
    $door = Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->sole();

    $this->actingAs($admin)->put("{$url}/{$door->id}", ['name' => 'Main gate'])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post($url, ['name' => 'main GATE'])->assertSessionHasErrors('name');
    $this->actingAs($admin)->post($url, ['name' => ''])->assertSessionHasErrors('name');
    $this->actingAs($admin)->post($url, ['name' => str_repeat('x', 61)])->assertSessionHasErrors('name');

    // Derivation: one create, one rename; the three refusals wrote nothing.
    expect($door->fresh()->name)->toBe('Main gate')
        ->and(Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->count())->toBe(1);
});

it('makes a door a pickup point and back, and keeps the switch on a rename that does not send it (ADR-0087 point 6)', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'checkpoints');

    $this->actingAs($admin)->post($url, ['name' => 'Infopoint', 'handsOverPickups' => true])->assertSessionHasNoErrors();
    $door = Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->sole();

    expect($door->hands_over_pickups)->toBeTrue()
        ->and($door->handsOverPickups())->toBeTrue();

    $this->actingAs($admin)
        ->get($url)
        ->assertInertia(fn (Assert $page) => $page->where('checkpoints.0.handsOverPickups', true));

    // A rename without the field keeps the switch; sending false turns it off.
    $this->actingAs($admin)->put("{$url}/{$door->id}", ['name' => 'Info desk'])->assertSessionHasNoErrors();
    expect($door->fresh()->hands_over_pickups)->toBeTrue();

    $this->actingAs($admin)->put("{$url}/{$door->id}", ['name' => 'Info desk', 'handsOverPickups' => false])->assertSessionHasNoErrors();
    expect($door->fresh()->hands_over_pickups)->toBeFalse();

    $this->actingAs($admin)->post($url, ['name' => 'Gate 2', 'handsOverPickups' => 'sometimes'])->assertSessionHasErrors('handsOverPickups');
    $this->actingAs($admin)->post($url, ['name' => 'Gate 3'])->assertSessionHasNoErrors();

    expect(Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->where('name', 'Gate 3')->sole()->hands_over_pickups)->toBeFalse();
});

it('deletes an unused door and refuses one with a device', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $free = Checkpoint::factory()->forEvent($eventId)->create();
    $busy = Checkpoint::factory()->forEvent($eventId)->create();
    EntranceDevice::factory()->create(['checkpoint_id' => $busy->id]);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'checkpoints');

    $this->actingAs($admin)->delete("{$url}/{$free->id}")->assertSessionHasNoErrors();
    $this->actingAs($admin)->delete("{$url}/{$busy->id}")->assertSessionHasErrors('checkpoint');

    expect(Checkpoint::withoutBrandScope()->whereKey($free->id)->exists())->toBeFalse()
        ->and(Checkpoint::withoutBrandScope()->whereKey($busy->id)->exists())->toBeTrue();
});

it('answers 404 for the console checkpoint and for another event\'s checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $console = Checkpoint::factory()->forEvent($eventId)->create(['kind' => CheckpointKind::Console]);
    $foreign = Checkpoint::factory()->forEvent((string) Str::ulid())->create();
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'checkpoints');

    foreach ([$console, $foreign] as $checkpoint) {
        $this->actingAs($admin)->put("{$url}/{$checkpoint->id}", ['name' => 'Renamed'])->assertNotFound();
        $this->actingAs($admin)->delete("{$url}/{$checkpoint->id}")->assertNotFound();
    }

    expect(Checkpoint::withoutBrandScope()->whereIn('id', [$console->id, $foreign->id])->count())->toBe(2);
});

it('is 403 without manage-checkpoints', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $nobody] = entranceConsole($brand, ['platform.access-admin']);
    $url = entranceConsoleUrl($operator, $eventId, 'checkpoints');

    $this->actingAs($nobody)->get($url)->assertForbidden();
    $this->actingAs($nobody)->post($url, ['name' => 'X'])->assertForbidden();
});

/**
 * D-ADM-09 (#620): the tab shows the station each door stands at, offers the
 * event's stations in a select, and points at a gap between a pickup station
 * and the pickup switch without closing it (I-CK1). Local helpers are
 * prefixed `checkpointsTab*`.
 */
function checkpointsTabStation(string $eventId, string $name, StationType $type = StationType::Checkin, array $state = []): EventStation
{
    return EventStation::factory()->forEvent($eventId)->ofType($type)->state(['name' => $name, ...$state])->create();
}

it('shows the station of each door and offers the stations on the plan, check-in and pickup first', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $coffee = checkpointsTabStation($eventId, 'Aaa Kaffee', StationType::CoffeeBar);
    $infopoint = checkpointsTabStation($eventId, 'Zzz Info', StationType::Infopoint);
    $pickup = checkpointsTabStation($eventId, 'Mmm Abholung', StationType::Pickup);
    $north = checkpointsTabStation($eventId, 'Einlass Nord', StationType::Checkin);
    $south = checkpointsTabStation($eventId, 'Einlass Süd', StationType::Checkin);
    // Not offered: another event's, a withdrawn one, a removed one.
    checkpointsTabStation((string) Str::ulid(), 'Fremd');
    checkpointsTabStation($eventId, 'Entwurf', StationType::Checkin, ['published' => false]);
    checkpointsTabStation($eventId, 'Weg', StationType::Checkin, ['removed' => true]);
    Checkpoint::factory()->forEvent($eventId)->atStation($north->id)->create(['name' => 'North gate']);
    Checkpoint::factory()->forEvent($eventId)->create(['name' => 'South gate']);
    [$operator, $admin] = entranceConsole($brand);

    $stations = $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'checkpoints'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkpoints.0.stationId', $north->id)
            ->where('checkpoints.0.station.name', 'Einlass Nord')
            ->where('checkpoints.0.station.type', 'checkin')
            ->where('checkpoints.0.station.typeLabel', 'Check-in')
            ->where('checkpoints.0.station.onPlan', true)
            ->where('checkpoints.1.stationId', null)
            // Derivation: the type's rank (check-in, pickup, the rest), then the
            // name; the other event's, the withdrawn and the removed are absent.
            ->has('stations', 5)
            ->where('stations.2.typeLabel', 'Pickup point'))
        ->inertiaProps('stations');

    expect(array_column($stations, 'id'))->toBe([$north->id, $south->id, $pickup->id, $coffee->id, $infopoint->id]);
});

it('keeps the station of a door that left the plan and says it is no longer on it', function (string $state): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $station = checkpointsTabStation($eventId, 'Einlass Nord', StationType::Checkin, match ($state) {
        'withdrawn' => ['published' => false],
        'switched off' => ['active' => false],
        'removed' => ['removed' => true],
    });
    Checkpoint::factory()->forEvent($eventId)->atStation($station->id)->create();
    // A binding to an id the read model never heard of reads the same.
    Checkpoint::factory()->forEvent($eventId)->atStation((string) Str::ulid())->create(['name' => 'Unknown']);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'checkpoints'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('checkpoints.0.stationId', $station->id)
            ->where('checkpoints.0.station.name', 'Einlass Nord')
            ->where('checkpoints.0.station.onPlan', false)
            ->where('checkpoints.1.name', 'Unknown')
            ->where('checkpoints.1.station', null)
            ->whereNot('checkpoints.1.stationId', null)
            // Not offered for a new choice.
            ->has('stations', 0));
})->with(['withdrawn', 'switched off', 'removed']);

it('binds and clears a station through the create and rename dialogs', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $north = checkpointsTabStation($eventId, 'Einlass Nord');
    $south = checkpointsTabStation($eventId, 'Einlass Süd');
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'checkpoints');

    $this->actingAs($admin)->post($url, ['name' => 'Lane 1', 'stationId' => $north->id])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post($url, ['name' => 'Lane 2', 'stationId' => $north->id])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post($url, ['name' => 'Side door'])->assertSessionHasNoErrors();

    $door = fn (string $name): Checkpoint => Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->where('name', $name)->sole();

    // Two doors share a station; a door created without one has none.
    expect($door('Lane 1')->station_id)->toBe($north->id)
        ->and($door('Lane 2')->station_id)->toBe($north->id)
        ->and($door('Side door')->station_id)->toBeNull();

    $this->actingAs($admin)->put("{$url}/{$door('Lane 2')->id}", ['name' => 'Lane 2', 'stationId' => $south->id])->assertSessionHasNoErrors();
    expect($door('Lane 2')->station_id)->toBe($south->id);

    $this->actingAs($admin)->put("{$url}/{$door('Lane 2')->id}", ['name' => 'Lane 2', 'stationId' => null])->assertSessionHasNoErrors();
    expect($door('Lane 2')->station_id)->toBeNull();
});

it('refuses a station of another event or one that is not on the plan, and a malformed id', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $foreign = checkpointsTabStation((string) Str::ulid(), 'Fremd');
    $withdrawn = checkpointsTabStation($eventId, 'Entwurf', StationType::Checkin, ['published' => false]);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'checkpoints');

    foreach ([$foreign->id, $withdrawn->id, (string) Str::ulid()] as $stationId) {
        $this->actingAs($admin)->post($url, ['name' => 'Lane', 'stationId' => $stationId])->assertSessionHasErrors('stationId');
    }

    $this->actingAs($admin)->post($url, ['name' => 'Lane', 'stationId' => 'not-a-ulid'])->assertSessionHasErrors('stationId');

    expect(Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->count())->toBe(0);
});

it('does not switch the pickup point on by a pickup station, and hints at the gap with one click', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $pickup = checkpointsTabStation($eventId, 'Abholung', StationType::Pickup);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'checkpoints');

    $this->actingAs($admin)->post($url, ['name' => 'Info desk', 'stationId' => $pickup->id])->assertSessionHasNoErrors();
    $door = Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->sole();

    // I-CK1: the binding alone sets nothing, and the tab says what is missing.
    expect($door->hands_over_pickups)->toBeFalse();
    $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('checkpoints.0.handsOverPickups', false)
        ->where('checkpoints.0.pickupHint', 'station_without_switch'));

    // The hint's one click: the same door and station, the switch on.
    $this->actingAs($admin)
        ->put("{$url}/{$door->id}", ['name' => 'Info desk', 'handsOverPickups' => true, 'stationId' => $pickup->id])
        ->assertSessionHasNoErrors();

    expect($door->fresh()->hands_over_pickups)->toBeTrue()
        ->and($door->fresh()->station_id)->toBe($pickup->id);
    $this->actingAs($admin)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('checkpoints.0.handsOverPickups', true)
        ->where('checkpoints.0.pickupHint', null));
});

it('hints when a door hands over pickups but stands at no pickup station of the plan', function (string $case): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->pickupPoint()->create(['name' => 'Info desk']);

    match ($case) {
        'no station' => null,
        'a check-in station' => $door->forceFill(['station_id' => checkpointsTabStation($eventId, 'Einlass Nord')->id])->save(),
        'a pickup station that is gone' => $door->forceFill(['station_id' => checkpointsTabStation($eventId, 'Abholung', StationType::Pickup, ['removed' => true])->id])->save(),
    };
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'checkpoints'))
        ->assertInertia(fn (Assert $page) => $page->where('checkpoints.0.pickupHint', 'switch_without_station'));
})->with(['no station', 'a check-in station', 'a pickup station that is gone']);

it('shows no hint when the station and the pickup switch agree, or neither is set', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $pickup = checkpointsTabStation($eventId, 'Abholung', StationType::Pickup);
    $checkin = checkpointsTabStation($eventId, 'Einlass Nord');
    Checkpoint::factory()->forEvent($eventId)->pickupPoint()->atStation($pickup->id)->create(['name' => 'A pickup desk']);
    Checkpoint::factory()->forEvent($eventId)->atStation($checkin->id)->create(['name' => 'B gate']);
    Checkpoint::factory()->forEvent($eventId)->create(['name' => 'C plain']);
    [$operator, $admin] = entranceConsole($brand);

    $rows = $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'checkpoints'))
        ->inertiaProps('checkpoints');

    expect(array_column($rows, 'pickupHint'))->toBe([null, null, null]);
});

it('reads the stations of the console\'s own event only', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherEventId] = attendeeFixture($brand, 'Other event');
    $mine = checkpointsTabStation($eventId, 'Einlass Nord');
    checkpointsTabStation($otherEventId, 'Einlass Süd');
    [$operator, $admin] = entranceConsole($brand);

    $stations = $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'checkpoints'))
        ->inertiaProps('stations');

    expect(array_column($stations, 'id'))->toBe([$mine->id]);
});
