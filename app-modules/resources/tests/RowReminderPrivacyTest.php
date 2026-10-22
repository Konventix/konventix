<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Resources\Gdpr\ResourcesGdprHandler;
use Konventix\Resources\Models\ResourceRowReminder;

/**
 * The receipts of the row-seat reminders name the person they were sent to
 * (#614, `resource_row_reminders`): they are exported with the subject, deleted
 * with them, and follow an account merge so the survivor is not reminded again
 * of what the closed account already was. Helper names prefixed `rowPrivacy*`
 * (Pest helpers are process-global).
 */
function rowPrivacyReceipt(string $userId, string $claimId = '', string $stage = '7d', string $sentAt = '2027-06-08 07:00:00'): ResourceRowReminder
{
    $receipt = new ResourceRowReminder([
        'claim_id' => $claimId !== '' ? $claimId : (string) Str::ulid(),
        'user_id' => $userId,
        'stage' => $stage,
        'sent_at' => $sentAt,
    ]);
    $receipt->forceFill(['brand_id' => app(BrandContext::class)->currentOrFail()->getKey()])->save();

    return $receipt;
}

it('exports the reminders the subject was sent, and nobody else\'s', function (): void {
    $this->withBrand();
    $subjectId = (string) Str::ulid();
    $claimId = (string) Str::ulid();
    rowPrivacyReceipt($subjectId, $claimId, '7d', '2027-06-08 07:00:00');
    rowPrivacyReceipt($subjectId, $claimId, '1d', '2027-06-14 07:00:00');
    rowPrivacyReceipt((string) Str::ulid(), $claimId, '7d');

    $export = (new ResourcesGdprHandler)->exportFor(SubjectRef::forUser($subjectId));

    expect($export['row_reminders'])->toBe([
        ['claim_id' => $claimId, 'stage' => '7d', 'sent_at' => '2027-06-08T07:00:00+00:00'],
        ['claim_id' => $claimId, 'stage' => '1d', 'sent_at' => '2027-06-14T07:00:00+00:00'],
    ]);
});

it('deletes the subject\'s receipts in both modes and leaves everybody else\'s', function (DeletionMode $mode): void {
    $this->withBrand();
    $subjectId = (string) Str::ulid();
    $otherId = (string) Str::ulid();
    rowPrivacyReceipt($subjectId);
    rowPrivacyReceipt($subjectId, stage: '1d');
    $others = rowPrivacyReceipt($otherId);

    (new ResourcesGdprHandler)->delete(SubjectRef::forUser($subjectId), $mode);
    // Idempotent: a re-dispatched request runs the fan-out again.
    (new ResourcesGdprHandler)->delete(SubjectRef::forUser($subjectId), $mode);

    expect(ResourceRowReminder::withoutBrandScope()->where('user_id', $subjectId)->count())->toBe(0)
        ->and(ResourceRowReminder::withoutBrandScope()->whereKey($others->id)->exists())->toBeTrue();
})->with([DeletionMode::Anonymize, DeletionMode::Erase]);

it('moves the closed account\'s receipts to the survivor, dropping those the survivor already has', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $claimId = (string) Str::ulid();
    $kept = rowPrivacyReceipt($closed, $claimId, '7d');
    $duplicate = rowPrivacyReceipt($closed, $claimId, '1d');
    rowPrivacyReceipt($survivor, $claimId, '1d');

    $report = identityMergeDispatch($survivor, $closed);

    expect(ResourceRowReminder::withoutBrandScope()->find($kept->id)->user_id)->toBe($survivor)
        ->and(ResourceRowReminder::withoutBrandScope()->find($duplicate->id))->toBeNull()
        ->and(ResourceRowReminder::withoutBrandScope()->where('user_id', $closed)->count())->toBe(0)
        ->and(ResourceRowReminder::withoutBrandScope()->where('user_id', $survivor)->count())->toBe(2)
        ->and(collect(identityMergeLines($report, 'resources'))->pluck('count', 'what')->all())->toBe(['Row seat reminders' => 1]);
});
