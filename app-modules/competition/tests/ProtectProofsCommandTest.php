<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Models\MediaItem;

/**
 * `competition:protect-proofs` (#322): proofs written before 0.21.0 are
 * library media at `{brand}/{ulid}.{ext}`. Every media id a report or a score
 * entry references becomes protected and moves under the protected prefix;
 * everything else in the library is left alone. Like every CLI test here the
 * ambient brand is forgotten first: a brand-scoped query would read nothing
 * and still report success.
 *
 * Helper names prefixed: Pest helpers are process-global.
 */
function protectProofsLegacyItem(string $brandId, string $name, string $mimeType = 'image/png'): string
{
    Storage::disk('media')->put("{$brandId}/{$name}.png", 'original-'.$name);
    Storage::disk('media')->put("{$brandId}/{$name}.thumb.webp", 'thumb-'.$name);

    return (string) MediaItem::factory()->create([
        'path' => "{$brandId}/{$name}.png",
        'mime_type' => $mimeType,
        'variants' => ['thumb' => "{$brandId}/{$name}.thumb.webp"],
    ])->getKey();
}

it('restricts and re-keys every proof a report or a score entry references, and leaves the rest of the library alone', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [$competition, $match] = competitionMatchWithProof($brandId);
    $reportProof = protectProofsLegacyItem($brandId, 'report');
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $reportProof])->save();

    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey(), 'sequence' => 2]);
    $entrant = Entrant::factory()->create(['competition_id' => $competition->getKey()]);
    $entryProof = protectProofsLegacyItem($brandId, 'entry');
    (new ScoreEntry([
        'stage_id' => $stage->getKey(),
        'entrant_id' => $entrant->getKey(),
        'value' => 41.9,
        'proof_media_id' => $entryProof,
    ]))->save();

    $bystander = protectProofsLegacyItem($brandId, 'banner');

    app(BrandContext::class)->forget();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 2 proof image(s).')
        ->assertSuccessful();

    foreach ([$reportProof, $entryProof] as $id) {
        $item = MediaItem::withoutBrandScope()->findOrFail($id);

        expect($item->access)->toBe(MediaAccess::Protected)
            ->and($item->path)->toMatch('#^'.$brandId.'/protected/[a-z0-9]{40}/#')
            ->and(Storage::disk('media')->exists($item->path))->toBeTrue();

        $this->get("/media/{$id}")->assertNotFound();
    }

    expect(Storage::disk('media')->exists("{$brandId}/report.png"))->toBeFalse()
        ->and(Storage::disk('media')->exists("{$brandId}/entry.thumb.webp"))->toBeFalse();

    // The brand's own artwork is not a proof: still library media, still served.
    expect(MediaItem::withoutBrandScope()->findOrFail($bystander)->access)->toBe(MediaAccess::Library)
        ->and(Storage::disk('media')->exists("{$brandId}/banner.png"))->toBeTrue();
    $this->get("/media/{$bystander}")->assertOk();

    // Idempotent: the second run changes nothing.
    $keys = MediaItem::withoutBrandScope()->whereIn('id', [$reportProof, $entryProof])->pluck('path', 'id')->all();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 0 proof image(s).')
        ->assertSuccessful();

    expect(MediaItem::withoutBrandScope()->whereIn('id', [$reportProof, $entryProof])->pluck('path', 'id')->all())->toBe($keys);
});

it('skips a reference to media that no longer exists without failing the run', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    [, $match] = competitionMatchWithProof((string) $brand->getKey());
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => (string) Str::ulid()])->save();

    app(BrandContext::class)->forget();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 0 proof image(s).')
        ->assertSuccessful();
});

it('refuses a referenced item whose stored type is not an image, reports it and leaves it untouched', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [, $match] = competitionMatchWithProof($brandId);
    $html = protectProofsLegacyItem($brandId, 'page', 'text/html');
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $html])->save();

    app(BrandContext::class)->forget();
    Log::spy();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 0 proof image(s).')
        ->expectsOutputToContain('1 referenced proof(s) are not an image')
        ->assertSuccessful();

    $item = MediaItem::withoutBrandScope()->findOrFail($html);

    expect($item->access)->toBe(MediaAccess::Library)
        ->and($item->path)->toBe("{$brandId}/page.png")
        ->and(Storage::disk('media')->exists("{$brandId}/page.png"))->toBeTrue();

    Log::shouldHaveReceived('warning')->once()->with('A competition proof is not an image and was not protected.', ['media_id' => $html]);
});
