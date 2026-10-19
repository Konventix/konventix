<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CreateEntranceDevice;
use Konventix\Admission\Actions\DeleteCheckpoint;
use Konventix\Admission\Actions\RevokeEntranceDevice;
use Konventix\Admission\Actions\SaveCheckpoint;
use Konventix\Admission\Actions\SaveEventDoorChecks;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Queries\DoorCheckpointsQuery;
use Konventix\Admission\Queries\EntranceDevicesQuery;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0015 for the Einlass setup (addendum §3.2, §3.3, R8): one denial per
 * Action (audited and logged, nothing written), one allow per Action through
 * the dispatcher inside a resolved console scope, the device's own revoke as
 * the entrance-device actor, the row half (foreign brand, unresolved scope)
 * and the three setup Queries. The tabs themselves stay pinned by
 * CheckpointsTabTest, EntranceDevicesTabTest and EntranceDoorChecksConsoleTest.
 */
it('refuses SaveCheckpoint without manage-checkpoints, audited', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, (string) Str::ulid());

    admissionAssertDenied(SaveCheckpoint::class, $summary, null, 'North gate');

    expect(Checkpoint::withoutBrandScope()->count())->toBe(0);
});

it('refuses DeleteCheckpoint without manage-checkpoints, audited', function (): void {
    $this->withBrand();
    $door = Checkpoint::factory()->create();

    admissionAssertDenied(DeleteCheckpoint::class, $door);

    expect(Checkpoint::withoutBrandScope()->whereKey($door->id)->exists())->toBeTrue();
});

it('refuses CreateEntranceDevice without manage-checkpoints, audited', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, (string) Str::ulid());

    admissionAssertDenied(CreateEntranceDevice::class, $summary, 'Tablet 1', null, now()->addDay(), (string) Str::ulid());

    expect(EntranceDevice::withoutBrandScope()->count())->toBe(0);
});

it('refuses SaveEventDoorChecks without manage-checkpoints, audited', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, (string) Str::ulid());

    admissionAssertDenied(SaveEventDoorChecks::class, $summary, [['label' => 'Wristband', 'scope' => 'every_entry']]);

    expect(EntranceEventProfile::withoutBrandScope()->count())->toBe(0);
});

it('refuses RevokeEntranceDevice without manage-checkpoints, audited', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    admissionAssertDenied(RevokeEntranceDevice::class, $lane['device']);

    expect($lane['device']->fresh()->revoked_at)->toBeNull();
});

it('lets an Entrance Desk console user set up the entrance through the dispatcher', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, (string) Str::ulid());
    [$operator, $desk] = entranceConsole($brand);
    admissionConsoleSignIn($operator, $desk);
    $dispatcher = app(ActionDispatcher::class);

    $door = $dispatcher->dispatch(SaveCheckpoint::class, $summary, null, 'North gate');
    $renamed = $dispatcher->dispatch(SaveCheckpoint::class, $summary, $door, 'Main gate');
    $issued = $dispatcher->dispatch(CreateEntranceDevice::class, $summary, 'Tablet 1', $door->id, now()->addDay(), (string) $desk->getKey());
    $dispatcher->dispatch(RevokeEntranceDevice::class, $issued->device, (string) $desk->getKey());
    $checks = $dispatcher->dispatch(SaveEventDoorChecks::class, $summary, [['label' => 'Wristband', 'scope' => 'every_entry']]);
    $spare = $dispatcher->dispatch(SaveCheckpoint::class, $summary, null, 'Side gate');
    $dispatcher->dispatch(DeleteCheckpoint::class, $spare);

    $revocation = AuditLogEntry::query()->where('action', 'admission.entrance-device.revoked')->sole();

    // Derivation: the console user revoked, so the entry names them and says console.
    expect($renamed->name)->toBe('Main gate')
        ->and($issued->device->fresh()->revoked_at)->not->toBeNull()
        ->and($revocation->context['revoked_by'])->toBe('console')
        ->and($revocation->actor_user_id)->toBe((string) $desk->getKey())
        ->and($checks)->toHaveCount(1)
        ->and(Checkpoint::withoutBrandScope()->whereKey($spare->id)->exists())->toBeFalse();
});

// R8 + R6: the device's own reset is the same Action, dispatched as the device actor.
it('lets the device revoke itself as the entrance-device actor, marked as the device\'s own act', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    app(ActionDispatcher::class)->as(Actor::system(EnsureEntranceDevice::ACTOR))
        ->dispatch(RevokeEntranceDevice::class, $lane['device']);

    $entry = AuditLogEntry::query()->where('action', 'admission.entrance-device.revoked')->sole();

    expect(EnsureEntranceDevice::ACTOR)->toBe('admission:entrance-device')
        ->and($lane['device']->fresh()->revoked_at)->not->toBeNull()
        ->and($entry->context['revoked_by'])->toBe('device')
        ->and($entry->actor_user_id)->toBeNull()
        ->and($entry->actor_type)->toBe('system')
        ->and($entry->actor_id)->toBe('admission:entrance-device');
});

it('marks a revocation by any other system actor as the system\'s, naming that actor', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    app(ActionDispatcher::class)->as(Actor::system('admission:housekeeping'))
        ->dispatch(RevokeEntranceDevice::class, $lane['device']);

    $entry = AuditLogEntry::query()->where('action', 'admission.entrance-device.revoked')->sole();

    expect($lane['device']->fresh()->revoked_at)->not->toBeNull()
        ->and($entry->context['revoked_by'])->toBe('system')
        ->and($entry->actor_user_id)->toBeNull()
        ->and($entry->actor_type)->toBe('system')
        ->and($entry->actor_id)->toBe('admission:housekeeping');
});

it('answers an event of a brand outside the console scope with a not-found, writing nothing', function (): void {
    $brand = $this->withBrand();
    [$operator, $desk] = entranceConsole($brand);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'entrance-setup-foreign']);
    $foreignSummary = ticketEventSummary($foreign, (string) Str::ulid());
    admissionConsoleSignIn($operator, $desk);

    expect(fn () => app(ActionDispatcher::class)->dispatch(SaveCheckpoint::class, $foreignSummary, null, 'North gate'))
        ->toThrow(ModelNotFoundException::class);
    expect(Checkpoint::withoutBrandScope()->count())->toBe(0);
});

it('refuses a person whose request never resolved a console scope', function (): void {
    $brand = $this->withBrand();
    $summary = ticketEventSummary($brand, (string) Str::ulid());
    [$operator, $desk] = entranceConsole($brand);
    admissionConsoleSignIn($operator, $desk, resolveScope: false);

    expect(fn () => app(ActionDispatcher::class)->dispatch(SaveCheckpoint::class, $summary, null, 'North gate'))
        ->toThrow(AuthorizationDenied::class);
});

it('refuses the Einlass setup Queries without manage-checkpoints, logged', function (string $query): void {
    Log::spy();
    $brand = $this->withBrand();
    [$operator, $nobody] = entranceConsole($brand, ['platform.access-admin']);
    admissionConsoleSignIn($operator, $nobody);

    expect(fn () => app(ActionDispatcher::class)->query($query))->toThrow(AuthorizationDenied::class);
    assertAuthorizationDeniedLogged($query);
})->with([EntranceSetupEventQuery::class, DoorCheckpointsQuery::class, EntranceDevicesQuery::class]);

it('narrows the Einlass setup Queries to the console scope and to the event\'s doors and devices', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $summary = ticketEventSummary($brand, $eventId);
    $lane = entranceTestLane($eventId);
    Checkpoint::factory()->forEvent($eventId)->create(['kind' => CheckpointKind::Console]);
    entranceTestLane();
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'entrance-setup-narrow']);
    $foreignSummary = ticketEventSummary($foreign, (string) Str::ulid());
    [$operator, $desk] = entranceConsole($brand);
    admissionConsoleSignIn($operator, $desk);
    $dispatcher = app(ActionDispatcher::class);

    // Derivation: one summary in scope; one door of the event (the console
    // checkpoint is not a door, the second lane is another event); one device.
    expect($dispatcher->query(EntranceSetupEventQuery::class, [$brand->id, $foreign->id])->pluck('event_id')->all())->toBe([$eventId])
        ->and($dispatcher->query(DoorCheckpointsQuery::class, $summary)->pluck('id')->all())->toBe([$lane['checkpoint']->id])
        ->and($dispatcher->query(EntranceDevicesQuery::class, $summary)->pluck('id')->all())->toBe([$lane['device']->id])
        ->and($dispatcher->query(DoorCheckpointsQuery::class, $foreignSummary)->count())->toBe(0)
        ->and($dispatcher->query(EntranceSetupEventQuery::class, [])->count())->toBe(0);
});
