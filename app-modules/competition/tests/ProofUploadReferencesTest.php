<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\SubmitScoreEntry;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Data\ScoreEntryData;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Proofs\ProofUploadReferences;
use Konventix\Platform\Actions\PruneUnattachedUploads;
use Konventix\Platform\Media\UploadReferences;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;

/**
 * #426: a proof is carried by a column, not a `MediaUsage` row, so Platform's
 * unattached-upload sweep must ask Competition before it deletes one.
 */
it('is tagged for the unattached-upload sweep', function (): void {
    $tagged = collect(iterator_to_array(app()->tagged(UploadReferences::TAG), false))->map(fn (object $r): string => $r::class);

    expect($tagged)->toContain(ProofUploadReferences::class);
});

it('keeps an old proof a score entry carries and sweeps a loose upload', function (): void {
    $brandId = (string) $this->withBrand()->getKey();
    Storage::fake('media');

    [, $field] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
        'proof_policy' => ProofPolicy::Optional,
    ]);
    $competition = $field[0]->competition;
    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey()]);
    $user = (string) Str::ulid();

    $attached = competitionStoredProof($brandId, $user);
    $loose = competitionStoredProof($brandId, $user);
    app(SubmitScoreEntry::class)->handle($stage, $field[0], new ScoreEntryData(value: 40.0, proofMediaId: $attached), $user);
    MediaItem::withoutBrandScope()->whereKey([$attached, $loose])->update(['created_at' => now()->subDays(30)]);
    // A usage row would already spare it; drop it to prove the column alone does.
    MediaUsage::withoutBrandScope()->where('media_item_id', $attached)->delete();

    $result = app(PruneUnattachedUploads::class)->handle(7);

    expect($result['deleted'])->toBe(1)
        ->and($result['referenced'])->toBe(1)
        ->and(MediaItem::withoutBrandScope()->whereKey($attached)->exists())->toBeTrue()
        ->and(MediaItem::withoutBrandScope()->whereKey($loose)->exists())->toBeFalse();
});
