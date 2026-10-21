<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Events\AdmissionLocked;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Platform\Events\AdmissionLockReleased;
use Konventix\Platform\Events\AdmissionLockRequested;

/**
 * #596, ADR-0085: what the first version of the ticket lock let through.
 * Keys that do not fit `admission_locks` are refused at the Action's door
 * instead of thrown by the database inside the synchronous listener, and
 * `admission:release-locks` repairs a lock its origin never gave up. The
 * race between a lock and its release is in `TicketLockRaceTest`. Helpers
 * prefixed `lockHardening*` (.ai/rules/tests.md).
 */
function lockHardeningRequest(Admission $ticket, array $overrides = []): AdmissionLockRequested
{
    return new AdmissionLockRequested(...array_merge([
        'admissionId' => $ticket->id,
        'brandId' => $ticket->brand_id,
        'eventId' => $ticket->event_id,
        'holderUserId' => (string) $ticket->holder_user_id,
        'originModule' => 'competition',
        'reason' => 'competition_entry',
        'referenceId' => (string) Str::ulid(),
        'label' => 'die Anmeldung zu „CS2 5on5“',
    ], $overrides));
}

it('refuses a request whose keys do not fit, without throwing and without writing', function (array $overrides): void {
    $this->withBrand();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create();
    Event::fake([AdmissionLocked::class, AdmissionUnlocked::class]);
    $request = lockHardeningRequest($ticket, $overrides);

    event($request);

    expect(AdmissionLock::withoutBrandScope()->count())->toBe(0);
    Event::assertNotDispatched(AdmissionLocked::class);
    Event::assertDispatched(AdmissionUnlocked::class, fn (AdmissionUnlocked $e): bool => $e->reason === 'refused'
        && $e->lockId === null
        && $e->admissionId === $ticket->id
        && $e->originModule === $request->originModule
        && $e->lockReason === $request->reason
        && $e->referenceId === $request->referenceId);
})->with([
    'an empty origin' => [['originModule' => '']],
    'an origin of 65 characters' => [['originModule' => str_repeat('o', 65)]],
    'an origin with a trailing space' => [['originModule' => 'competition ']],
    'an empty reason' => [['reason' => '']],
    'a reason of 65 characters' => [['reason' => str_repeat('r', 65)]],
    'a reference that is no ULID' => [['referenceId' => 'entry-4711']],
    'a reference longer than a ULID' => [['referenceId' => str_repeat('0', 40)]],
]);

it('accepts keys of exactly 64 characters', function (): void {
    $this->withBrand();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create();

    event(lockHardeningRequest($ticket, ['originModule' => str_repeat('o', 64), 'reason' => str_repeat('ü', 64)]));

    expect(AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->value('reason'))->toBe(str_repeat('ü', 64));
});

it('releases nothing, and throws nothing, for a release naming keys no lock can have', function (): void {
    $this->withBrand();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create();
    $request = lockHardeningRequest($ticket);
    event($request);
    Event::fake([AdmissionUnlocked::class]);

    event(new AdmissionLockReleased($ticket->brand_id, str_repeat('o', 65), $request->referenceId));
    event(new AdmissionLockReleased($ticket->brand_id, 'competition', 'entry-4711'));

    expect(AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->exists())->toBeTrue();
    Event::assertNotDispatched(AdmissionUnlocked::class);
});

it('lists a ticket\'s locks on a dry run and leaves them', function (): void {
    $this->withBrand();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create();
    $request = lockHardeningRequest($ticket);
    event($request);

    $exit = Artisan::call('admission:release-locks', ['admission' => $ticket->id, '--dry-run' => true]);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain($request->referenceId)->toContain('die Anmeldung zu „CS2 5on5“')->toContain('Dry run')
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->count())->toBe(1);
});

it('releases a forgotten lock by hand, narrowed by origin, and announces it as released', function (): void {
    $this->withBrand();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create();
    $entry = lockHardeningRequest($ticket);
    $order = lockHardeningRequest($ticket, ['originModule' => 'commerce', 'reason' => 'pickup_order', 'label' => 'die Vorbestellung 4711']);
    event($entry);
    event($order);
    Event::fake([AdmissionUnlocked::class]);

    $exit = Artisan::call('admission:release-locks', ['admission' => $ticket->id, '--origin' => 'competition']);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('Released 1 lock(s)')
        ->and(AdmissionLock::withoutBrandScope()->where('admission_id', $ticket->id)->pluck('origin_module')->all())->toBe(['commerce']);
    Event::assertDispatchedTimes(AdmissionUnlocked::class, 1);
    Event::assertDispatched(AdmissionUnlocked::class, fn (AdmissionUnlocked $e): bool => $e->reason === 'released'
        && $e->originModule === 'competition'
        && $e->referenceId === $entry->referenceId);
});

it('says so when a ticket has no lock to release', function (): void {
    $this->withBrand();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create();

    $exit = Artisan::call('admission:release-locks', ['admission' => $ticket->id]);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('has no matching locks');
});
