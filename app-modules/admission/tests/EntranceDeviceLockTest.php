<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\SetEntranceDeviceLock;
use Konventix\Admission\Doors\DeviceLockHash;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Compliance\Models\AuditLogEntry;

/**
 * The door's PIN lock on the server side (#657, D-LCK-01..07): the hash recipe
 * the tablet verifies, the delta that carries it, and the console that sets
 * it. The tablet's half is `resources/js/entrance/lib/doorLock.test.ts`, which
 * reads the same fixture file.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

/**
 * @return list<array{pin: string, salt: string, iterations: int, hash: string}>
 */
function lockVectors(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/fixtures/door-lock-vector.json'), true, flags: JSON_THROW_ON_ERROR)['vectors'];
}

it('derives the hash the door verifies: the shared fixed test vectors', function (): void {
    foreach (lockVectors() as $vector) {
        // Derivation: the vectors were computed once with hash_pbkdf2 and are
        // pinned in a file that vitest reads too; if either side drifts, one
        // of the two suites goes red.
        expect(DeviceLockHash::derive($vector['pin'], $vector['salt'], $vector['iterations']))->toBe($vector['hash']);
    }
});

it('makes a fresh salt every time and a hash that verifies against it', function (): void {
    $a = DeviceLockHash::make('4711');
    $b = DeviceLockHash::make('4711');

    expect($a['salt'])->not->toBe($b['salt'])
        ->and($a['hash'])->not->toBe($b['hash'])
        ->and($a['iterations'])->toBe(DeviceLockHash::ITERATIONS)
        ->and(strlen($a['salt']))->toBe(32)
        ->and(DeviceLockHash::derive('4711', $a['salt'], $a['iterations']))->toBe($a['hash'])
        ->and(DeviceLockHash::derive('4712', $a['salt'], $a['iterations']))->not->toBe($a['hash']);
});

it('sends no lock with the delta of a device without a PIN', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    $response = $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($lane['token']))->assertOk();

    expect($response->json())->toHaveKey('lock')
        ->and($response->json('lock'))->toBeNull();
});

it('sends salt, iterations, hash and idle seconds with the delta of a device with a PIN, and only to that device', function (): void {
    $this->withBrand();
    $locked = entranceTestLane();
    $locked['device']->forceFill([
        'lock_pin_salt' => '000102030405060708090a0b0c0d0e0f',
        'lock_pin_iterations' => 1000,
        'lock_pin_hash' => lockVectors()[0]['hash'],
        'lock_idle_minutes' => 15,
    ])->save();
    $plain = entranceTestLane($locked['eventId']);

    $response = $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($locked['token']))->assertOk();

    // Derivation: 15 idle minutes are 900 seconds; the other device on the
    // same event has no PIN and is told nothing.
    expect($response->json('lock'))->toBe([
        'salt' => '000102030405060708090a0b0c0d0e0f',
        'iterations' => 1000,
        'hash' => lockVectors()[0]['hash'],
        'idle_seconds' => 900,
    ]);

    $this->getJson('/api/entrance/delta?since=0', entranceTestHeaders($plain['token']))->assertOk()->assertJsonPath('lock', null);
});

it('keeps the salt and hash out of a serialised device', function (): void {
    $this->withBrand();
    $device = EntranceDevice::factory()->withLockPin('4711')->create();

    expect($device->toArray())->not->toHaveKeys(['lock_pin_salt', 'lock_pin_hash'])
        ->and($device->hasLockPin())->toBeTrue();
});

it('sets a PIN from the console, hashed, with the idle time and an audit entry without the PIN', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $lane = entranceTestLane($eventId);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, "devices/{$lane['device']->id}/lock");

    $this->actingAs($admin)
        ->put($url, ['pin' => '482913', 'idleMinutes' => 15])
        ->assertSessionHasNoErrors()
        ->assertRedirect(entranceConsoleUrl($operator, $eventId, 'devices'));

    $device = $lane['device']->fresh();
    $entry = AuditLogEntry::query()->where('action', 'admission.entrance-device.lock-changed')->sole();

    expect($device->hasLockPin())->toBeTrue()
        ->and($device->lock_idle_minutes)->toBe(15)
        ->and($device->lock_pin_iterations)->toBe(DeviceLockHash::ITERATIONS)
        ->and(DeviceLockHash::derive('482913', $device->lock_pin_salt, $device->lock_pin_iterations))->toBe($device->lock_pin_hash)
        ->and($entry->actor_user_id)->toBe($admin->id)
        ->and($entry->context['pin'])->toBe('set')
        ->and($entry->context['idle_minutes'])->toBe(15)
        // Derivation: neither the PIN nor its salt or hash may land in the audit trail.
        ->and(json_encode($entry->context))->not->toContain('482913')
        ->and(json_encode($entry->context))->not->toContain($device->lock_pin_hash)
        ->and(json_encode($entry->context))->not->toContain($device->lock_pin_salt);

    // The console page says a PIN exists and nothing more.
    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId, 'devices'))
        ->assertInertia(function (Assert $page) use ($device): void {
            $row = collect($page->toArray()['props']['devices'])->firstWhere('id', $device->id);

            expect($row['hasLockPin'])->toBeTrue()
                ->and($row['lockIdleMinutes'])->toBe(15)
                ->and(json_encode($page->toArray()['props']))->not->toContain($device->lock_pin_hash);
        });
});

it('changes a PIN, keeps it when the field is empty, and removes it on request', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $lane = entranceTestLane($eventId);
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, "devices/{$lane['device']->id}/lock");

    $this->actingAs($admin)->put($url, ['pin' => '1234', 'idleMinutes' => 5])->assertSessionHasNoErrors();
    $first = $lane['device']->fresh()->lock_pin_hash;

    $this->actingAs($admin)->put($url, ['pin' => '', 'idleMinutes' => 1])->assertSessionHasNoErrors();
    expect($lane['device']->fresh()->lock_pin_hash)->toBe($first)
        ->and($lane['device']->fresh()->lock_idle_minutes)->toBe(1);

    $this->actingAs($admin)->put($url, ['pin' => '9876', 'idleMinutes' => 1])->assertSessionHasNoErrors();
    expect($lane['device']->fresh()->lock_pin_hash)->not->toBe($first);

    $this->actingAs($admin)->put($url, ['removePin' => true, 'idleMinutes' => 1])->assertSessionHasNoErrors();
    $removed = $lane['device']->fresh();

    expect($removed->hasLockPin())->toBeFalse()
        ->and($removed->lockPayload())->toBeNull()
        ->and(AuditLogEntry::query()->where('action', 'admission.entrance-device.lock-changed')->orderBy('created_at')->get()
            ->map(fn ($entry) => $entry->context['pin'])->all())->toContain('set', 'unchanged', 'changed', 'removed');
});

it('audits nothing when nothing changed', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $lane = entranceTestLane($eventId);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)->put(entranceConsoleUrl($operator, $eventId, "devices/{$lane['device']->id}/lock"), ['idleMinutes' => 5])->assertSessionHasNoErrors();

    expect(AuditLogEntry::query()->where('action', 'admission.entrance-device.lock-changed')->count())->toBe(0);
});

it('refuses a PIN that is not 4 to 8 digits, a stray idle time, both a PIN and its removal, and a revoked device', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $lane = entranceTestLane($eventId);
    $revoked = entranceTestLane($eventId);
    $revoked['device']->forceFill(['revoked_at' => now()])->save();
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, "devices/{$lane['device']->id}/lock");

    $this->actingAs($admin)->put($url, ['pin' => '123', 'idleMinutes' => 5])->assertSessionHasErrors('pin');
    $this->actingAs($admin)->put($url, ['pin' => '123456789', 'idleMinutes' => 5])->assertSessionHasErrors('pin');
    $this->actingAs($admin)->put($url, ['pin' => '12ab', 'idleMinutes' => 5])->assertSessionHasErrors('pin');
    $this->actingAs($admin)->put($url, ['pin' => '1234', 'idleMinutes' => 7])->assertSessionHasErrors('idleMinutes');
    $this->actingAs($admin)->put($url, ['idleMinutes' => 5, 'pin' => '1234', 'removePin' => true])->assertSessionHasErrors('pin');
    $this->actingAs($admin)
        ->put(entranceConsoleUrl($operator, $eventId, "devices/{$revoked['device']->id}/lock"), ['pin' => '1234', 'idleMinutes' => 5])
        ->assertSessionHasErrors('pin');

    expect($lane['device']->fresh()->hasLockPin())->toBeFalse()
        ->and($revoked['device']->fresh()->hasLockPin())->toBeFalse();
});

it('is 403 without manage-checkpoints and 404 for another event\'s device', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherEventId] = attendeeFixture($brand);
    $lane = entranceTestLane($eventId);
    $foreign = entranceTestLane($otherEventId);
    [$operator, $admin] = entranceConsole($brand);
    [, $nobody] = entranceConsole($brand, ['platform.access-admin']);
    $body = ['pin' => '1234', 'idleMinutes' => 5];

    $this->actingAs($nobody)->put(entranceConsoleUrl($operator, $eventId, "devices/{$lane['device']->id}/lock"), $body)->assertForbidden();
    $this->actingAs($admin)->put(entranceConsoleUrl($operator, $eventId, "devices/{$foreign['device']->id}/lock"), $body)->assertNotFound();
    $this->actingAs($admin)->put(entranceConsoleUrl($operator, $eventId, 'devices/'.Str::ulid().'/lock'), $body)->assertNotFound();

    expect($lane['device']->fresh()->hasLockPin())->toBeFalse()
        ->and($foreign['device']->fresh()->hasLockPin())->toBeFalse();
});

it('refuses SetEntranceDeviceLock without manage-checkpoints, audited', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    admissionAssertDenied(SetEntranceDeviceLock::class, $lane['device'], '1234', false, 5, (string) Str::ulid());

    expect($lane['device']->fresh()->hasLockPin())->toBeFalse();
});

it('never writes the PIN to the log', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $lane = entranceTestLane($eventId);
    [$operator, $admin] = entranceConsole($brand);
    Log::spy();

    $this->actingAs($admin)->put(entranceConsoleUrl($operator, $eventId, "devices/{$lane['device']->id}/lock"), ['pin' => '5550199', 'idleMinutes' => 5]);

    Log::shouldNotHaveReceived('info', fn (...$args): bool => str_contains(json_encode($args), '5550199'));
    expect(true)->toBeTrue();
});

it('has a reversible, additive migration', function (): void {
    $columns = ['lock_pin_salt', 'lock_pin_hash', 'lock_pin_iterations', 'lock_idle_minutes'];
    $migration = require __DIR__.'/../database/migrations/2026_11_08_100000_add_pin_lock_to_entrance_devices_table.php';

    expect(Schema::hasColumns('entrance_devices', $columns))->toBeTrue();

    $migration->down();
    expect(Schema::hasColumn('entrance_devices', 'lock_pin_hash'))->toBeFalse()
        // Derivation: nothing else of the table went with it.
        ->and(Schema::hasColumns('entrance_devices', ['token_hash', 'lane_id', 'expires_at']))->toBeTrue();

    $migration->up();
    expect(Schema::hasColumns('entrance_devices', $columns))->toBeTrue();
});
