<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Admission\Actions\RotateEntranceSigningKey;
use Konventix\Admission\Models\EntranceSigningKey;
use Konventix\Competition\Data\LeaderboardSettings;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\ScoreEntry;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Theme;

it('runs pending migrations when auto migration is enabled', function () {
    config(['database.auto_migrate' => true]);

    $this->artisan('konventix:migrate')
        ->doesntExpectOutputToContain('skipping automatic migration')
        ->assertSuccessful();
});

it('skips migration when the operator disabled it via AUTO_MIGRATE', function () {
    config(['database.auto_migrate' => false]);

    $this->artisan('konventix:migrate')
        ->expectsOutputToContain('AUTO_MIGRATE=false — skipping automatic migration.')
        ->assertSuccessful();
});

test('konventix:migrate syncs permissions after migrating', function () {
    Permission::query()->delete();

    $this->artisan('konventix:migrate')->assertSuccessful();

    expect(Permission::query()->count())->toBeGreaterThan(0);
});

test('konventix:migrate skips everything when auto migration is off', function () {
    config()->set('database.auto_migrate', false);
    Permission::query()->delete();

    $this->artisan('konventix:migrate')
        ->expectsOutputToContain('AUTO_MIGRATE=false')
        ->assertSuccessful();

    expect(Permission::query()->count())->toBe(0);
});

// #287: a brand with no active entrance signing key answers 500 on every
// ticket download, and brands built by `konventix:install` or a seeder
// never pass through `CreateBrand`, so nothing announces their creation.
// The backfill rides the migrator role rather than adding a deploy step.
test('konventix:migrate mints a missing entrance signing key and leaves an existing one alone', function () {
    config()->set('database.auto_migrate', true);

    $without = Brand::factory()->create(['slug' => 'migrate-no-key']);
    $with = Brand::factory()->create(['slug' => 'migrate-has-key']);

    $kept = app(RotateEntranceSigningKey::class)->handle($with->getKey());

    $this->artisan('konventix:migrate')->assertSuccessful();

    $active = fn (string $brandId) => EntranceSigningKey::withoutBrandScope()
        ->where('brand_id', $brandId)
        ->whereNull('retired_at')
        ->pluck('id');

    expect($active($without->getKey()))->toHaveCount(1)
        ->and($active($with->getKey())->all())->toBe([$kept->getKey()]);
});

// ADR-0074: the new root template loads themes as files; a brand without
// its brand theme would lose its colours until somebody saved its theme.
test('konventix:migrate gives every brand its brand theme after migrating', function () {
    config()->set('database.auto_migrate', true);

    $brand = Brand::factory()->create(['slug' => 'migrate-theme', 'theme_tokens' => ['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff']]);

    $this->artisan('konventix:migrate')->assertSuccessful();

    expect(Theme::query()->brandThemeOf((string) $brand->getKey())->first()?->document->tokens)
        ->toBe(['accent' => 'hsl(210 90% 45%)', 'on-accent' => '#ffffff']);
});

// #322: proofs written before 0.21.0 are library media anybody holding the
// ULID can fetch; the migrator role restricts and re-keys them on the deploy.
test('konventix:migrate protects the proof images a competition references', function () {
    config()->set('database.auto_migrate', true);
    Storage::fake('media');

    $brand = $this->withBrand();
    $brandId = (string) $brand->getKey();
    Storage::disk('media')->put("{$brandId}/legacy-proof.png", 'proof-bytes');

    $proof = (string) MediaItem::factory()->create(['path' => "{$brandId}/legacy-proof.png"])->getKey();
    $competition = Competition::factory()->create();
    $stage = Stage::factory()->leaderboard(new LeaderboardSettings)->create(['competition_id' => $competition->getKey()]);
    $entrant = Entrant::factory()->create(['competition_id' => $competition->getKey()]);

    (new ScoreEntry([
        'stage_id' => $stage->getKey(),
        'entrant_id' => $entrant->getKey(),
        'value' => 41.9,
        'proof_media_id' => $proof,
    ]))->save();

    app(BrandContext::class)->forget();

    $this->artisan('konventix:migrate')->assertSuccessful();

    $item = MediaItem::withoutBrandScope()->findOrFail($proof);

    expect($item->access)->toBe(MediaAccess::Protected)
        ->and($item->path)->toMatch('#^'.$brandId.'/protected/[a-z0-9]{40}/legacy-proof\.png$#')
        ->and(Storage::disk('media')->get($item->path))->toBe('proof-bytes');
});
