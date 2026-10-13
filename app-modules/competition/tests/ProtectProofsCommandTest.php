<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Storage\DiskResolver;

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

it('restricts a referenced item whose stored type is not an image without moving it, and reports it', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [, $match] = competitionMatchWithProof($brandId);
    $html = protectProofsLegacyItem($brandId, 'page', 'text/html');
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $html])->save();

    $this->get("/media/{$html}")->assertOk();

    app(BrandContext::class)->forget();
    Log::spy();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 0 proof image(s).')
        ->expectsOutputToContain('1 referenced proof(s) are not an image')
        ->assertSuccessful();

    $item = MediaItem::withoutBrandScope()->findOrFail($html);

    // Restricted, so /media/{id} stops serving it; not re-keyed.
    expect($item->access)->toBe(MediaAccess::Protected)
        ->and($item->path)->toBe("{$brandId}/page.png")
        ->and(Storage::disk('media')->exists("{$brandId}/page.png"))->toBeTrue();

    $this->withBrand($brand);
    $this->get("/media/{$html}")->assertNotFound();

    Log::shouldHaveReceived('warning')->once()->with('A competition proof is not an image and was restricted, not moved.', ['media_id' => $html]);
});

it('skips and reports a referenced item another module has claimed', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [, $match] = competitionMatchWithProof($brandId);
    $gallery = protectProofsLegacyItem($brandId, 'gallery');
    app(MediaLibrary::class)->recordUsage($gallery, 'gallery', 'image', (string) Str::ulid());
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $gallery])->save();

    app(BrandContext::class)->forget();
    Log::spy();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 0 proof image(s).')
        ->expectsOutputToContain('1 referenced proof(s) are claimed by another module')
        ->assertSuccessful();

    $item = MediaItem::withoutBrandScope()->findOrFail($gallery);

    expect($item->access)->toBe(MediaAccess::Library)
        ->and($item->path)->toBe("{$brandId}/gallery.png");

    Log::shouldHaveReceived('warning')->once()->with('A competition proof is claimed by another module and was not protected.', ['media_id' => $gallery]);
});

it('reports a failing read of the references and still exits 0', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');

    [, $match] = competitionMatchWithProof((string) $brand->getKey());
    $legacy = protectProofsLegacyItem((string) $brand->getKey(), 'report');
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $legacy])->save();

    app(BrandContext::class)->forget();

    $armed = true;
    DB::listen(function ($query) use (&$armed): void {
        if ($armed && str_contains($query->sql, 'media_items')) {
            throw new RuntimeException('the read failed');
        }
    });

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('could not be read')
        ->assertSuccessful();

    $armed = false;

    expect(MediaItem::withoutBrandScope()->findOrFail($legacy)->access)->toBe(MediaAccess::Library);
});

it('counts a move that fails, exits 0, and the next run removes the stale public key', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    $disk = Storage::fake('media');

    [, $match] = competitionMatchWithProof($brandId);
    $legacy = protectProofsLegacyItem($brandId, 'report');
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $legacy])->save();

    app(BrandContext::class)->forget();

    // The copy and the row update succeed, the delete of the old keys does not.
    $flaky = Mockery::mock($disk);
    $flaky->shouldReceive('delete')->once()->andThrow(new RuntimeException('bucket unreachable'));
    app(DiskResolver::class)->use('media', $flaky);

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 0 proof image(s).')
        ->expectsOutputToContain('1 proof image(s) could not be moved or cleaned up')
        ->assertSuccessful();

    $item = MediaItem::withoutBrandScope()->findOrFail($legacy);

    // Protected and keyed, with a public copy of the old keys left behind.
    expect($item->access)->toBe(MediaAccess::Protected)
        ->and($item->path)->toMatch('#^'.$brandId.'/protected/#')
        ->and($disk->exists("{$brandId}/report.png"))->toBeTrue()
        ->and($disk->exists("{$brandId}/report.thumb.webp"))->toBeTrue();

    app(DiskResolver::class)->use('media', $disk);

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 1 proof image(s).')
        ->assertSuccessful();

    expect($disk->exists("{$brandId}/report.png"))->toBeFalse()
        ->and($disk->exists("{$brandId}/report.thumb.webp"))->toBeFalse()
        ->and($disk->exists($item->path))->toBeTrue();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 0 proof image(s).')
        ->assertSuccessful();
});

it('resumes an item that was restricted but never moved', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [, $match] = competitionMatchWithProof($brandId);
    $legacy = protectProofsLegacyItem($brandId, 'report');
    MediaItem::withoutBrandScope()->whereKey($legacy)->update(['access' => MediaAccess::Protected->value]);
    app(RequestMemo::class)->forgetPrefix('media-item:');
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $legacy])->save();

    app(BrandContext::class)->forget();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 1 proof image(s).')
        ->assertSuccessful();

    expect(MediaItem::withoutBrandScope()->findOrFail($legacy)->path)->toMatch('#^'.$brandId.'/protected/[a-z0-9]{40}/report\.png$#')
        ->and(Storage::disk('media')->exists("{$brandId}/report.png"))->toBeFalse();
});

it('protects the proofs of two brands in one run', function (): void {
    $first = $this->withBrand();
    Storage::fake('media');
    $ids = [];

    foreach ([$first, Brand::factory()->create()] as $brand) {
        $this->withBrand($brand);
        $brandId = (string) $brand->getKey();

        [, $match] = competitionMatchWithProof($brandId);
        $ids[$brandId] = protectProofsLegacyItem($brandId, 'report');
        MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
            ->forceFill(['proof_media_id' => $ids[$brandId]])->save();
    }

    app(BrandContext::class)->forget();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 2 proof image(s).')
        ->assertSuccessful();

    foreach ($ids as $brandId => $id) {
        expect(MediaItem::withoutBrandScope()->findOrFail($id)->path)->toMatch('#^'.$brandId.'/protected/[a-z0-9]{40}/report\.png$#');
    }
});

it('leaves a referenced public gallery image alone (#430)', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::fake('media');

    [, $match] = competitionMatchWithProof($brandId);
    $image = protectProofsLegacyItem($brandId, 'public');
    MediaItem::withoutBrandScope()->whereKey($image)->update(['access' => MediaAccess::Public->value]);
    app(RequestMemo::class)->forgetPrefix('media-item:');
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $image])->save();

    app(BrandContext::class)->forget();

    $this->artisan('competition:protect-proofs')
        ->expectsOutputToContain('Protected 0 proof image(s).')
        ->assertSuccessful();

    $item = MediaItem::withoutBrandScope()->findOrFail($image);

    expect($item->access)->toBe(MediaAccess::Public)
        ->and($item->path)->toBe("{$brandId}/public.png");
});

it('does not look at the storage again for an item whose old keys were checked clean (#430)', function (): void {
    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    $disk = Storage::fake('media');

    [, $match] = competitionMatchWithProof($brandId);
    $legacy = protectProofsLegacyItem($brandId, 'report');
    MatchResultReport::query()->where('competition_match_id', $match->getKey())->sole()
        ->forceFill(['proof_media_id' => $legacy])->save();

    app(BrandContext::class)->forget();

    $this->artisan('competition:protect-proofs')->expectsOutputToContain('Protected 1 proof image(s).')->assertSuccessful();

    expect(MediaItem::withoutBrandScope()->findOrFail($legacy)->legacy_keys_checked_at)->not->toBeNull();

    // A stale copy that appears after the clean check is not searched for:
    // the second run reads rows only.
    $disk->put("{$brandId}/report.png", 'stale');

    $this->artisan('competition:protect-proofs')->expectsOutputToContain('Protected 0 proof image(s).')->assertSuccessful();

    expect($disk->exists("{$brandId}/report.png"))->toBeTrue();
});
