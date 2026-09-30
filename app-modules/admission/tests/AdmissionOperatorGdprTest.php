<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Gdpr\AdmissionGdprHandler;
use Konventix\Admission\Models\CheckIn;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;

/**
 * The door operator is personal data of the crew member (#328, spec §8):
 * exported with them, forgotten on erasure — while the check-in itself stays,
 * because it is the guest's attendance record.
 */
it('exports the check-ins a person operated, without the guest', function (): void {
    $this->withBrand();
    $operatorId = (string) Str::ulid();

    $first = CheckIn::factory()->create(['operator_user_id' => $operatorId, 'direction' => 'in', 'scanned_at' => now()->subHour()]);
    $second = CheckIn::factory()->create(['operator_user_id' => $operatorId, 'direction' => 'out', 'scanned_at' => now()]);
    CheckIn::factory()->create(['operator_user_id' => (string) Str::ulid()]);
    CheckIn::factory()->create(['operator_label' => 'Kim from the bar']);

    $export = (new AdmissionGdprHandler)->exportFor(SubjectRef::forUser($operatorId));

    // Derivation: two rows name this person as operator, oldest first. The
    // other user's row and the free-text row (no user id) are not theirs.
    expect($export['operated_check_ins'])->toBe([
        ['id' => $first->id, 'admission_id' => $first->admission_id, 'direction' => 'in', 'result' => 'accepted', 'scanned_at' => $first->fresh()->scanned_at->toIso8601String()],
        ['id' => $second->id, 'admission_id' => $second->admission_id, 'direction' => 'out', 'result' => 'accepted', 'scanned_at' => $second->fresh()->scanned_at->toIso8601String()],
    ]);
});

it('nulls both operator columns of the erased person, in both modes, and keeps every row', function (DeletionMode $mode): void {
    $this->withBrand();
    $operatorId = (string) Str::ulid();
    $otherId = (string) Str::ulid();

    $mine = CheckIn::factory()->create(['operator_user_id' => $operatorId, 'operator_label' => 'Kim (legacy)']);
    $theirs = CheckIn::factory()->create(['operator_user_id' => $otherId]);
    $typed = CheckIn::factory()->create(['operator_label' => 'Kim from the bar']);

    (new AdmissionGdprHandler)->delete(SubjectRef::forUser($operatorId), $mode);

    // Derivation: three rows before and after — nothing is deleted. Only the
    // erased person's row loses id and label; another user's id stays, and a
    // free-text label naming no user cannot be attributed, so it stays.
    expect(CheckIn::query()->count())->toBe(3)
        ->and($mine->fresh()->operator_user_id)->toBeNull()
        ->and($mine->fresh()->operator_label)->toBeNull()
        ->and($theirs->fresh()->operator_user_id)->toBe($otherId)
        ->and($typed->fresh()->operator_label)->toBe('Kim from the bar');
})->with([DeletionMode::Anonymize, DeletionMode::Erase]);
