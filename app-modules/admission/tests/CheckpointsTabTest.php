<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;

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
