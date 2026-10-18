<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CheckInFromDevice;
use Konventix\Admission\Actions\SynchronizeCancellationBatch;
use Konventix\Admission\Actions\SynchronizeScanBatch;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\CheckInBatchSynchronized;
use Konventix\Admission\Events\CheckInRejected;
use Konventix\Admission\Events\EntranceDeviceRevoked;
use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Queries\EntranceAdmissionQuery;
use Konventix\Admission\Queries\EntranceAdmissionSearchQuery;
use Konventix\Admission\Queries\EntranceDeltaQuery;
use Konventix\Admission\Queries\EntranceSigningKeysQuery;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 for the door devices (addendum R6, R7, R12): the three device
 * Actions run for the entrance-device actor only (a person is refused,
 * audited and logged), the API runs them as that actor, and the device
 * Queries read the device's own brand and event — and nothing for a person.
 * The API's 401/404/409/422/429 and its headers stay pinned by EntranceApiTest,
 * CheckInFromDeviceTest, EntranceSearchEndpointTest, EntranceCancellationsApiTest
 * and EntranceDeviceLifecycleTest.
 */
it('refuses CheckInFromDevice to a person, audited, writing nothing', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create(['event_id' => $lane['eventId']]);

    admissionAssertDenied(CheckInFromDevice::class, $lane['device'], $admission, 'in', [], 'person-scan', null, null, now());

    expect(CheckIn::withoutBrandScope()->count())->toBe(0);
});

it('refuses SynchronizeScanBatch to a person, audited, writing nothing', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    admissionAssertDenied(SynchronizeScanBatch::class, $lane['device'], $lane['checkpoint'], [['token' => 'not-a-token', 'client_scan_id' => 'person-batch']]);

    expect(CheckIn::withoutBrandScope()->count())->toBe(0);
});

it('refuses SynchronizeCancellationBatch to a person, audited', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();

    admissionAssertDenied(SynchronizeCancellationBatch::class, $lane['device'], []);
});

it('lets the entrance-device actor run the three device Actions', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create(['event_id' => $lane['eventId']]);
    $door = app(ActionDispatcher::class)->as(Actor::system(EnsureEntranceDevice::ACTOR));

    $checkIn = $door->dispatch(CheckInFromDevice::class, $lane['device'], $admission, 'in', [], 'device-scan-1', null, null, now());
    $batch = $door->dispatch(SynchronizeScanBatch::class, $lane['device'], $lane['checkpoint'], []);
    $cancellations = $door->dispatch(SynchronizeCancellationBatch::class, $lane['device'], []);

    expect($checkIn->client_scan_id)->toBe('device-scan-1')
        ->and($checkIn->admission_id)->toBe($admission->id)
        ->and($batch)->toBe(['results' => [], 'accepted' => 0, 'rejected' => 0, 'duplicates' => 0])
        ->and($cancellations)->toBe(['results' => [], 'cancelled' => 0, 'refused' => 0]);
});

// R6: the API dispatches as the named device actor (the events are raised
// while the dispatcher runs the Action, so the current actor is visible).
it('runs the scan upload, the device check-in and the self-reset as admission:entrance-device', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create(['event_id' => $lane['eventId']]);
    $actors = [];
    $record = function () use (&$actors): void {
        $actors[] = app(ActorContext::class)->current()?->id;
    };
    Event::listen(CheckInBatchSynchronized::class, $record);
    Event::listen(AdmissionCheckedIn::class, $record);
    Event::listen(CheckInRejected::class, $record);
    Event::listen(EntranceDeviceRevoked::class, $record);
    $headers = entranceTestHeaders($lane['token']);

    $this->postJson('/api/entrance/scans', ['scans' => [['token' => 'not-a-token', 'client_scan_id' => 'actor-scan']]], $headers)->assertOk();
    $this->postJson("/api/entrance/admissions/{$admission->id}/check-in", ['client_scan_id' => 'actor-check-in'], $headers)->assertOk();
    $this->postJson('/api/entrance/device/revoke', [], $headers)->assertNoContent();

    // Derivation: the batch event, the scan's and the check-in's verdict
    // events and the revocation were all raised inside the device actor; the
    // revocation's audit row names it (§5 #13).
    $revoked = AuditLogEntry::query()->where('action', 'admission.entrance-device.revoked')->sole();

    expect($actors)->not->toBeEmpty()
        ->and(array_values(array_unique($actors)))->toBe([EnsureEntranceDevice::ACTOR])
        ->and($revoked->actor_type)->toBe('system')
        ->and($revoked->actor_id)->toBe(EnsureEntranceDevice::ACTOR);
});

it('reads the device Queries for the device actor only, in its own brand and event', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    ticketSigningKey($brand);
    $mine = entranceSearchTicket($lane['eventId'], 'Door Sample');
    entranceSearchTicket((string) Str::ulid(), 'Door Elsewhere');
    $foreign = entranceSearchTicket($lane['eventId'], 'Door Foreign');
    entranceSearchMoveToBrand($foreign, Brand::factory()->create());
    $door = app(ActionDispatcher::class)->as(Actor::system(EnsureEntranceDevice::ACTOR));

    // Derivation: of three "Door" tickets one is of another event and one of
    // another brand; a two-letter term is below MIN_LENGTH.
    expect($door->query(EntranceAdmissionQuery::class, $lane['device'])->pluck('id')->all())->toBe([$mine->id])
        ->and($door->query(EntranceAdmissionSearchQuery::class, $lane['device'], 'door')->get()->pluck('id')->all())->toBe([$mine->id])
        ->and($door->query(EntranceAdmissionSearchQuery::class, $lane['device'], 'do')->get()->all())->toBe([])
        ->and($door->query(EntranceSigningKeysQuery::class, $lane['device'])->count())->toBe(1);

    // Another system actor (a listener's, say) reads nothing either.
    expect(app(ActionDispatcher::class)->as(Actor::system('admission:test'))->query(EntranceAdmissionQuery::class, $lane['device'])->count())->toBe(0);

    $this->actingAs(User::factory()->create());
    $person = app(ActionDispatcher::class);

    expect($person->query(EntranceAdmissionQuery::class, $lane['device'])->count())->toBe(0)
        ->and($person->query(EntranceSigningKeysQuery::class, $lane['device'])->count())->toBe(0)
        ->and($person->query(EntranceAdmissionSearchQuery::class, $lane['device'], 'door')->get()->all())->toBe([])
        ->and($person->query(EntranceDeltaQuery::class, $lane['device'], 0)->get()->all())->toBe([]);
});

// §5 #13: the door search's audit row names the device actor, not ('user', null).
it('audits a door search as the entrance-device actor', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    ticketSigningKey($brand);
    entranceSearchTicket($lane['eventId'], 'Door Sample');

    $this->getJson('/api/entrance/search?q=door', entranceTestHeaders($lane['token']))->assertOk();

    $row = AuditLogEntry::query()->where('action', 'admission.entrance-search')->sole();

    expect($row->actor_type)->toBe('system')
        ->and($row->actor_id)->toBe(EnsureEntranceDevice::ACTOR);
});
