<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\CreateEntranceDevice;
use Konventix\Admission\Actions\RevokeEntranceDevice;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Compliance\Models\AuditLogEntry;

/**
 * Creating and revoking a door device from the console (entrance PWA design
 * §4.2, D-ENT-01): the token is generated here, only its hash is stored, and
 * both acts leave an audit entry with the actor.
 *
 * Every test runs at 2026-10-16 18:00 UTC. Local helpers are prefixed
 * `deviceActions*` (Pest helpers are process-global).
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

function deviceActionsFailure(Closure $run): ValidationException
{
    try {
        $run();
    } catch (ValidationException $failure) {
        return $failure;
    }

    throw new RuntimeException('Expected a ValidationException.');
}

it('creates a device whose plaintext token authenticates and is stored only as a hash', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $door = Checkpoint::factory()->forEvent($eventId)->create(['name' => 'North gate']);
    $actor = (string) Str::ulid();
    $expiry = CarbonImmutable::parse('2026-10-17 06:00:00', 'UTC');

    $issued = app(CreateEntranceDevice::class)->handle($summary, 'Tablet 1', $door->id, $expiry, $actor);

    $stored = EntranceDevice::withoutBrandScope()->sole();

    // Derivation: 48 random characters, hashed with SHA-256 (64 hex characters);
    // the row carries the door, the brand, the label, the expiry and the actor.
    expect(strlen($issued->token))->toBe(48)
        ->and($stored->token_hash)->toBe(EntranceDevice::hashToken($issued->token))
        ->and($stored->token_hash)->not->toContain($issued->token)
        ->and($stored->brand_id)->toBe($brand->id)
        ->and($stored->checkpoint_id)->toBe($door->id)
        ->and($stored->label)->toBe('Tablet 1')
        ->and($stored->expires_at?->equalTo($expiry))->toBeTrue()
        ->and($stored->created_by_user_id)->toBe($actor)
        ->and($issued->device->is($stored))->toBeTrue();

    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($issued->token))->assertOk();
});

it('creates Haupteingang when the event has no door, and reuses the oldest door when it has one', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $create = app(CreateEntranceDevice::class);
    $expiry = now()->addDay();

    // The console checkpoint is not a door, so an event with only that one has none.
    Checkpoint::factory()->forEvent($eventId)->create(['name' => 'Console', 'kind' => CheckpointKind::Console]);

    $first = $create->handle($summary, 'A', null, $expiry, (string) Str::ulid());
    $second = $create->handle($summary, 'B', null, $expiry, (string) Str::ulid());

    $doors = Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->get();

    // Derivation: the first call finds no door and creates one; the second
    // finds it. One door named Haupteingang, both devices on it.
    expect($doors)->toHaveCount(1)
        ->and($doors->first()?->name)->toBe(CreateEntranceDevice::DEFAULT_CHECKPOINT_NAME)
        ->and($doors->first()?->brand_id)->toBe($brand->id)
        ->and($first->device->checkpoint_id)->toBe($doors->first()?->id)
        ->and($second->device->checkpoint_id)->toBe($doors->first()?->id);
});

it('refuses a checkpoint that is not a door of this event and brand', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $elsewhere = Checkpoint::factory()->forEvent((string) Str::ulid())->create();
    $console = Checkpoint::factory()->forEvent($eventId)->create(['kind' => CheckpointKind::Console]);
    $create = app(CreateEntranceDevice::class);

    foreach ([$elsewhere->id, $console->id, (string) Str::ulid()] as $checkpointId) {
        $failure = deviceActionsFailure(fn () => $create->handle($summary, 'X', $checkpointId, now()->addDay(), (string) Str::ulid()));

        expect($failure->errors())->toHaveKey('checkpointId');
    }

    expect(EntranceDevice::withoutBrandScope()->count())->toBe(0);
});

it('refuses an expiry that is not in the future', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);

    // Derivation: "now" is 18:00; an expiry of exactly 18:00 is not in the future.
    $failure = deviceActionsFailure(fn () => app(CreateEntranceDevice::class)->handle($summary, 'X', null, now(), (string) Str::ulid()));

    expect($failure->errors())->toHaveKey('expiresAt')
        ->and(EntranceDevice::withoutBrandScope()->count())->toBe(0)
        ->and(Checkpoint::withoutBrandScope()->count())->toBe(0);
});

it('audits creation with the actor, the label and the door, and never the token', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $actor = (string) Str::ulid();

    $issued = app(CreateEntranceDevice::class)->handle($summary, 'Tablet 1', null, now()->addDay(), $actor);

    $entry = AuditLogEntry::query()->where('action', 'admission.entrance-device.created')->sole();

    expect($entry->subject_id)->toBe($issued->device->id)
        ->and($entry->brand_id)->toBe($brand->id)
        ->and($entry->actor_user_id)->toBe($actor)
        ->and($entry->context['label'])->toBe('Tablet 1')
        ->and($entry->context['checkpoint_id'])->toBe($issued->device->checkpoint_id)
        ->and($entry->context['event_id'])->toBe($eventId)
        ->and(json_encode($entry->context))->not->toContain($issued->token);
});

it('revokes a device: the next request is 401, one audit entry, and a second revoke adds none', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    $actor = (string) Str::ulid();
    $revoke = app(RevokeEntranceDevice::class);

    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($lane['token']))->assertOk();

    $revoke->handle($lane['device'], $actor);
    $revoke->handle($lane['device'], $actor);

    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($lane['token']))->assertStatus(401);

    $entries = AuditLogEntry::query()->where('action', 'admission.entrance-device.revoked')->get();

    // Derivation: revoked once; the repeat finds `revoked_at` set and stops.
    expect($lane['device']->fresh()->revoked_at)->not->toBeNull()
        ->and($entries)->toHaveCount(1)
        ->and($entries->first()?->subject_id)->toBe($lane['device']->id)
        ->and($entries->first()?->brand_id)->toBe($brand->id)
        ->and($entries->first()?->actor_user_id)->toBe($actor)
        ->and($entries->first()?->context['event_id'])->toBe($lane['eventId'])
        ->and($entries->first()?->context['checkpoint_id'])->toBe($lane['checkpoint']->id);
});

it('lets a device revoke itself: 204, revoked_at set, one audit entry without an actor user, then 401', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    $other = entranceTestLane();

    $this->postJson('/api/entrance/device/revoke', [], entranceTestHeaders($lane['token']))
        ->assertNoContent();

    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($lane['token']))->assertStatus(401);
    // Idempotent from the caller's side: the revoked token is simply refused.
    $this->postJson('/api/entrance/device/revoke', [], entranceTestHeaders($lane['token']))->assertStatus(401);

    $entries = AuditLogEntry::query()->where('action', 'admission.entrance-device.revoked')->get();

    // Derivation: one self-revocation, no user behind it ("system"), marked as the device's own act.
    expect($lane['device']->fresh()->revoked_at)->not->toBeNull()
        ->and($entries)->toHaveCount(1)
        ->and($entries->first()?->subject_id)->toBe($lane['device']->id)
        ->and($entries->first()?->brand_id)->toBe($brand->id)
        ->and($entries->first()?->actor_user_id)->toBeNull()
        ->and($entries->first()?->actor_type)->toBe('system')
        ->and($entries->first()?->context['revoked_by'])->toBe('device')
        ->and($entries->first()?->context['event_id'])->toBe($lane['eventId'])
        // It only ever revokes itself: the neighbour keeps working.
        ->and($other['device']->fresh()->revoked_at)->toBeNull();

    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($other['token']))->assertOk();
});

it('refuses a self-revocation without a token or with an unknown one', function (): void {
    $this->withBrand();

    $this->postJson('/api/entrance/device/revoke')->assertStatus(401);
    $this->postJson('/api/entrance/device/revoke', [], entranceTestHeaders('nope'))->assertStatus(401);
});

it('marks a console revocation as the console\'s', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    app(RevokeEntranceDevice::class)->handle($lane['device'], (string) Str::ulid());

    $entry = AuditLogEntry::query()->where('action', 'admission.entrance-device.revoked')->sole();

    expect($entry->context['revoked_by'])->toBe('console')
        ->and($entry->actor_user_id)->not->toBeNull();
});
