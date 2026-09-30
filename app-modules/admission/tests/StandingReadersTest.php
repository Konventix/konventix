<?php

declare(strict_types=1);

use Konventix\Admission\Models\Admission;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Admission\Support\OwedDoorChecks;

/**
 * Everything that asks "is this ticket in?" reads standing rows only (a
 * cancelled check-in never happened as far as presence, owed checks,
 * re-entry, refunds and holder changes are concerned).
 */
it('reads the latest direction from standing rows only', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create(['event_id' => $lane['eventId']]);

    cancelTestCheckIn($lane, $admission, '2026-10-16T10:00:00+00:00', 'in');
    cancelTestCheckIn($lane, $admission, '2026-10-16T10:05:00+00:00', 'out');
    $undone = cancelTestCheckIn($lane, $admission, '2026-10-16T10:10:00+00:00', 'in');

    expect(LatestAcceptedCheckIn::direction($admission->brand_id, $admission->id, null))->toBe('in');

    $undone->forceFill(['cancelled_at' => now()])->save();

    // Derivation: rows in 10:00, out 10:05, in 10:10 (cancelled) => the latest standing row is the out.
    expect(LatestAcceptedCheckIn::direction($admission->brand_id, $admission->id, null))->toBe('out');
});

it('owes a document check again when the check-in that answered it was cancelled', function (): void {
    $this->withBrand();
    $lane = entranceTestLane();
    $admission = Admission::factory()->create([
        'event_id' => $lane['eventId'],
        'entry_conditions' => [[
            'key' => 'student-id',
            'label' => 'Student ID',
            'verification' => OwedDoorChecks::VERIFICATION_DOCUMENT_AT_DOOR,
            'document_hint' => null,
        ]],
    ]);
    $checkIn = cancelTestCheckIn($lane, $admission, '2026-10-16T10:00:00+00:00', 'in', [
        'conditions_checked' => [['key' => 'student-id', 'outcome' => 'confirmed']],
    ]);

    expect(OwedDoorChecks::for($admission, null))->toBe([]);

    $checkIn->forceFill(['cancelled_at' => now()])->save();

    expect(array_column(OwedDoorChecks::for($admission->fresh(), null), 'key'))->toBe(['student-id']);
});

it('has no reader of accepted check-ins that forgot to skip cancelled rows', function (): void {
    // A guard, not a behaviour test: a new `where('result', CheckInResult::Accepted)`
    // must go through `standing()` (or, on a plain builder, also test `cancelled_at`).
    $offenders = [];

    foreach (glob(base_path('app-modules/*/src/{,*/,*/*/}*.php'), GLOB_BRACE) ?: [] as $file) {
        $source = (string) file_get_contents($file);

        $readsAccepted = preg_match('/where\(\s*\'(check_ins\.)?result\'\s*,\s*CheckInResult::Accepted/', $source) === 1;

        if ($readsAccepted && ! str_contains($source, 'standing()') && ! str_contains($source, 'cancelled_at')) {
            $offenders[] = str_replace(base_path().'/', '', $file);
        }
    }

    expect($offenders)->toBe([]);
});
