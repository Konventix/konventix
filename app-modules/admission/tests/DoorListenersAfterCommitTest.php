<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Admission\Events\CheckInRejected;
use Konventix\Admission\Listeners\ProjectPresenceOnAdmissionCheckedIn;
use Konventix\Admission\Listeners\QueueLabelOnFirstCheckIn;
use Konventix\Admission\Models\CheckIn;
use Konventix\Commerce\Models\CheckedInAdmission;
use Konventix\Competition\Listeners\ProjectAdmissionPresenceOnCheckedIn;
use Konventix\Registration\Listeners\RecordDoorVerification;

/**
 * #718: `AdmissionCheckedIn` and `CheckInRejected` are fired inside the door's
 * transaction, and the door treats a failed scan as a refusal (ADR-0033). What
 * only records or tells follows the commit and cannot fail a scan; Commerce's
 * refund-block projection (ADR-0037) stays inside it, because a committed scan
 * the refund guard never heard of would let a used ticket be refunded.
 */
it('queues every consumer of an accepted scan after the commit except the refund guard', function (string $class): void {
    expect(is_subclass_of($class, ShouldQueue::class))->toBeTrue("{$class} must be queued")
        ->and((new ReflectionClass($class))->getProperty('afterCommit')->getDefaultValue())->toBeTrue()
        ->and((new ReflectionClass($class))->getProperty('tries')->getDefaultValue())->toBeGreaterThan(1)
        ->and(method_exists($class, 'failed') || $class === ProjectPresenceOnAdmissionCheckedIn::class || $class === QueueLabelOnFirstCheckIn::class)->toBeTrue();
})->with([
    ProjectPresenceOnAdmissionCheckedIn::class,
    QueueLabelOnFirstCheckIn::class,
    RecordDoorVerification::class,
    ProjectAdmissionPresenceOnCheckedIn::class,
]);

it('answers an accepted scan and leaves the follow-up work to the queue', function (): void {
    $brand = $this->withBrand();
    Queue::fake();
    $lane = entranceTestLane();
    $admission = attendeeTicket($brand, $lane['eventId'], ticketPerson());
    $scanId = (string) Str::uuid();

    $this->postJson("/api/entrance/admissions/{$admission->id}/check-in", [
        'client_scan_id' => $scanId,
        'scanned_at' => '2026-10-16T20:00:00+02:00',
    ], entranceTestHeaders($lane['token']))
        ->assertOk()
        ->assertJsonPath('result', 'accepted');

    $queued = Queue::pushed(CallQueuedListener::class)->map(fn (CallQueuedListener $job): string => $job->class)->all();

    expect(CheckIn::query()->where('client_scan_id', $scanId)->exists())->toBeTrue()
        ->and($queued)->toContain(RecordDoorVerification::class)
        ->and($queued)->toContain(ProjectAdmissionPresenceOnCheckedIn::class)
        ->and($queued)->toContain(ProjectPresenceOnAdmissionCheckedIn::class);
});

it('still rolls the scan back when the refund guard cannot be fed', function (): void {
    $brand = $this->withBrand();
    Queue::fake();
    $lane = entranceTestLane();
    $admission = attendeeTicket($brand, $lane['eventId'], ticketPerson());
    $scanId = (string) Str::uuid();
    CheckedInAdmission::creating(function (): void {
        throw new LogicException('projection bug');
    });

    $this->postJson("/api/entrance/admissions/{$admission->id}/check-in", [
        'client_scan_id' => $scanId,
        'scanned_at' => '2026-10-16T20:00:00+02:00',
    ], entranceTestHeaders($lane['token']))
        ->assertServerError();

    expect(CheckIn::query()->where('client_scan_id', $scanId)->exists())->toBeFalse();
});

it('keeps a refusal a refusal when its metric cannot be written, and reports it', function (): void {
    $brand = $this->withBrand();
    Exceptions::fake();
    Cache::partialMock()->shouldReceive('remember')
        ->withArgs(fn (string $key): bool => str_starts_with($key, 'platform:brand-slug:'))
        ->andThrow(new RuntimeException('redis down'));

    DB::transaction(function () use ($brand): void {
        event(new CheckInRejected(
            checkInId: (string) Str::ulid(),
            admissionId: (string) Str::ulid(),
            eventId: (string) Str::ulid(),
            brandId: $brand->id,
            checkpointId: null,
            reasonCode: 'nonce_superseded',
            scannedAt: '2026-10-16T20:00:00+02:00',
        ));
    });

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'redis down');
});
