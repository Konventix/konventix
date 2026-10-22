<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\LockAdmission;
use Konventix\Admission\Actions\ReleaseAdmissionLocks;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Exceptions\AdmissionLockedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * The lock order of ADR-0085 (#596), raced for real on two connections: a
 * second PDO handle runs `LockAdmission` inside a transaction it has not
 * committed, and the test's own connection then tries what races it, with
 * a short `lock_timeout`. Waiting is the proof — a release that did not
 * wait would find no row, return 0, and leave the lock orphaned once the
 * other side commits.
 *
 * The other connection sees only committed rows, so RefreshDatabase's
 * wrapping transaction goes (`DB::rollBack()`, `.ai/rules/tests.md`): every
 * row here commits, and the next test re-migrates. Helpers prefixed
 * `lockRace*` (.ai/rules/tests.md).
 */
const LOCK_RACE_CONNECTION = 'admission_lock_race';

beforeEach(function (): void {
    DB::rollBack();

    config(['database.connections.'.LOCK_RACE_CONNECTION => config('database.connections.'.config('database.default'))]);
    $this->lockRaceMain = config('database.default');
});

afterEach(function (): void {
    DB::setDefaultConnection($this->lockRaceMain);
    DB::statement('SET lock_timeout = 0');

    $race = DB::connection(LOCK_RACE_CONNECTION);

    while ($race->transactionLevel() > 0) {
        $race->rollBack();
    }

    DB::purge(LOCK_RACE_CONNECTION);
    RefreshDatabaseState::$migrated = false;
});

/**
 * Runs the real `LockAdmission` on the second connection and leaves its
 * transaction open: the advisory lock, the admission row lock and the new
 * lock row are all held, the row invisible to everybody else.
 */
function lockRaceLockInFlight(Admission $ticket, string $referenceId, string $mainConnection): void
{
    DB::connection(LOCK_RACE_CONNECTION)->beginTransaction();
    DB::setDefaultConnection(LOCK_RACE_CONNECTION);

    try {
        app(LockAdmission::class)->handle(
            admissionId: $ticket->id,
            brandId: $ticket->brand_id,
            eventId: $ticket->event_id,
            holderUserId: (string) $ticket->holder_user_id,
            originModule: 'competition',
            reason: 'competition_entry',
            referenceId: $referenceId,
            label: 'die Anmeldung zu „CS2 5on5“',
        );
    } finally {
        DB::setDefaultConnection($mainConnection);
    }
}

it('makes a release wait for a lock of the same reference still in flight, and then release it', function (): void {
    // The brand TestCase made in setUp() went with the rollback.
    $this->withBrand(Brand::factory()->create());
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create();
    $reference = (string) Str::ulid();

    lockRaceLockInFlight($ticket, $reference, $this->lockRaceMain);

    DB::statement("SET lock_timeout = '300ms'");

    expect(fn () => app(ReleaseAdmissionLocks::class)->handle($ticket->brand_id, 'competition', $reference))
        ->toThrow(QueryException::class, 'lock timeout');

    DB::statement('SET lock_timeout = 0');
    DB::connection(LOCK_RACE_CONNECTION)->commit();

    expect(app(ReleaseAdmissionLocks::class)->handle($ticket->brand_id, 'competition', $reference))->toBe(1)
        ->and(AdmissionLock::withoutBrandScope()->where('reference_id', $reference)->exists())->toBeFalse();
});

it('makes a holder change wait for a lock in flight, and then refuse it', function (): void {
    // The brand TestCase made in setUp() went with the rollback.
    $this->withBrand(Brand::factory()->create());
    $buyer = User::factory()->create();
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create(['buyer_user_id' => $buyer->id]);

    lockRaceLockInFlight($ticket, (string) Str::ulid(), $this->lockRaceMain);

    DB::statement("SET lock_timeout = '300ms'");

    expect(fn () => app(UnassignHolder::class)->handle($ticket, UnassignHolder::ACTOR_MANAGER, $buyer->id, UnassignHolder::REASON_MANAGER))
        ->toThrow(QueryException::class, 'lock timeout');

    DB::statement('SET lock_timeout = 0');
    DB::connection(LOCK_RACE_CONNECTION)->commit();

    expect(fn () => app(UnassignHolder::class)->handle($ticket, UnassignHolder::ACTOR_MANAGER, $buyer->id, UnassignHolder::REASON_MANAGER))
        ->toThrow(AdmissionLockedException::class);

    expect($ticket->fresh()->holder_user_id)->not->toBeNull();
});

it('lets a release of another reference pass a lock in flight', function (): void {
    // The brand TestCase made in setUp() went with the rollback.
    $this->withBrand(Brand::factory()->create());
    $ticket = Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create();
    $other = (string) Str::ulid();
    AdmissionLock::factory()->forAdmission(Admission::factory()->forRegistration((string) Str::ulid())->assigned()->create())
        ->create(['reference_id' => $other]);

    lockRaceLockInFlight($ticket, (string) Str::ulid(), $this->lockRaceMain);

    DB::statement("SET lock_timeout = '300ms'");

    // Another reference on another ticket: no advisory lock and no row in common.
    expect(app(ReleaseAdmissionLocks::class)->handle($ticket->brand_id, 'competition', $other))->toBe(1);
});
