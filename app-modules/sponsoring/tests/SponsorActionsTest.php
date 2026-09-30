<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\DeleteSponsor;
use Konventix\Sponsoring\Actions\UpdateSponsor;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Keeping a brand's sponsors (event sponsors design D-SPO-01, 02, 05): a
 * landscape logo out of the brand's own library, a usage recorded so the
 * library cannot delete it, an http(s) link, and no delete while an event
 * still shows the sponsor.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

it('creates a sponsor with a landscape logo, trims the name and records the logo as used', function (): void {
    $brand = $this->withBrand();
    $logo = sponsoringLogo($brand, 400, 200);

    $sponsor = app(CreateSponsor::class)->handle(
        (string) $brand->getKey(),
        sponsoringInput($logo, ['name' => '  Hexatech  ', 'description' => '**Switches** for the LAN']),
    );

    expect($sponsor->brand_id)->toBe($brand->getKey())
        ->and($sponsor->name)->toBe('Hexatech')
        ->and($sponsor->description)->toBe('**Switches** for the LAN')
        ->and($sponsor->active)->toBeTrue()
        ->and(MediaUsage::withoutBrandScope()
            ->where('media_item_id', $logo)
            ->where('module', 'sponsoring')
            ->where('entity_type', 'sponsor')
            ->where('entity_id', $sponsor->getKey())
            ->exists())->toBeTrue();
});

it('refuses a square or portrait logo, light or dark, and a file that is no image', function (): void {
    $brand = $this->withBrand();
    $wide = sponsoringLogo($brand, 400, 200);
    // Derivation: landscape means width > height, so 300×300 is refused too.
    $square = sponsoringLogo($brand, 300, 300);
    $portrait = sponsoringLogo($brand, 200, 400);
    // The factory's path has no file behind it: nothing to measure.
    $notAnImage = (string) MediaItem::factory()->create()->getKey();

    foreach ([[$square, null, 'logoMediaId'], [$wide, $portrait, 'logoDarkMediaId'], [$notAnImage, null, 'logoMediaId']] as [$light, $dark, $field]) {
        expect(fn () => app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput($light, ['logoDarkMediaId' => $dark])))
            ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey($field));
    }

    expect(Sponsor::query()->count())->toBe(0);
});

it('refuses another brand\'s image', function (): void {
    $home = $this->withBrand();
    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'spo-actions-other']);
    $foreign = sponsoringLogo($other, 400, 200);

    expect(fn () => app(CreateSponsor::class)->handle((string) $home->getKey(), sponsoringInput($foreign)))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('logoMediaId'));
});

it('takes an optional dark logo and records one usage when both logos are the same file', function (): void {
    $brand = $this->withBrand();
    $light = sponsoringLogo($brand);
    $dark = sponsoringLogo($brand);

    $both = app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput($light, ['logoDarkMediaId' => $dark]));
    $same = app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput($light, ['name' => 'Twice', 'logoDarkMediaId' => $light]));

    expect($both->logo_dark_media_id)->toBe($dark)
        ->and(MediaUsage::withoutBrandScope()->where('entity_id', $both->getKey())->count())->toBe(2)
        // Derivation: a usage is per item and entity, so one file worn twice
        // by one sponsor is one usage.
        ->and(MediaUsage::withoutBrandScope()->where('entity_id', $same->getKey())->count())->toBe(1);
});

it('keeps an unchanged logo without measuring it again, and moves the usage when the logo changes', function (): void {
    $brand = $this->withBrand();

    // A sponsor whose logo cannot be measured (its factory file does not
    // exist): renaming it must still work — the logo is not what changed.
    $legacy = Sponsor::factory()->create();
    $renamed = app(UpdateSponsor::class)->handle($legacy, sponsoringInput($legacy->logo_media_id, ['name' => 'Renamed']));

    expect($renamed->name)->toBe('Renamed');

    $first = sponsoringLogo($brand);
    $second = sponsoringLogo($brand);
    $sponsor = app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput($first));

    app(UpdateSponsor::class)->handle($sponsor, sponsoringInput($second));

    expect(MediaUsage::withoutBrandScope()->where('media_item_id', $first)->exists())->toBeFalse()
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $second)->where('entity_id', $sponsor->getKey())->exists())->toBeTrue();

    // A changed logo is measured like a new one.
    $portrait = sponsoringLogo($brand, 100, 300);

    expect(fn () => app(UpdateSponsor::class)->handle($sponsor, sponsoringInput($portrait)))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('logoMediaId'));
});

it('accepts only http and https links of at most 2048 characters', function (string $url, bool $valid): void {
    $attempt = fn (): SponsorInput => SponsorInput::validateAndCreate([
        'name' => 'Hexatech',
        'url' => $url,
        'logoMediaId' => (string) Str::ulid(),
        'logoDarkMediaId' => null,
        'description' => null,
        'active' => true,
    ]);

    if ($valid) {
        expect($attempt())->toBeInstanceOf(SponsorInput::class);

        return;
    }

    expect($attempt)->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('url'));
})->with([
    'https' => ['https://hexatech.example', true],
    'http with a query' => ['http://hexatech.example/partners?ref=lan', true],
    'javascript' => ['javascript:alert(1)', false],
    'ftp' => ['ftp://hexatech.example', false],
    'no scheme' => ['hexatech.example', false],
    // Derivation: 25 characters of prefix + 2030 = 2055 > 2048.
    'too long' => ['https://hexatech.example/'.str_repeat('a', 2030), false],
]);

it('refuses to delete a sponsor an event still shows, and deletes it with its usages once free', function (): void {
    $brand = $this->withBrand();
    $logo = sponsoringLogo($brand);
    $sponsor = app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput($logo));

    $selection = new EventSponsor(['event_id' => (string) Str::ulid(), 'sponsor_id' => $sponsor->getKey(), 'position' => 0]);
    $selection->save();

    expect(fn () => app(DeleteSponsor::class)->handle($sponsor))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('sponsor'));
    expect(Sponsor::query()->whereKey($sponsor->getKey())->exists())->toBeTrue();

    $selection->delete();
    app(DeleteSponsor::class)->handle($sponsor);

    expect(Sponsor::query()->whereKey($sponsor->getKey())->exists())->toBeFalse()
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $logo)->exists())->toBeFalse();
});

it('releases the dark logo\'s usage when an update removes it, and re-checks a changed dark logo', function (): void {
    $brand = $this->withBrand();
    $light = sponsoringLogo($brand);
    $dark = sponsoringLogo($brand);
    $sponsor = app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput($light, ['logoDarkMediaId' => $dark]));

    $portrait = sponsoringLogo($brand, 100, 300);

    expect(fn () => app(UpdateSponsor::class)->handle($sponsor, sponsoringInput($light, ['logoDarkMediaId' => $portrait])))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('logoDarkMediaId'));

    app(UpdateSponsor::class)->handle($sponsor, sponsoringInput($light));

    expect($sponsor->fresh()->logo_dark_media_id)->toBeNull()
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $dark)->exists())->toBeFalse()
        ->and(MediaUsage::withoutBrandScope()->where('media_item_id', $light)->exists())->toBeTrue();
});

it('releases both usages when a sponsor with a dark logo is deleted', function (): void {
    $brand = $this->withBrand();
    $light = sponsoringLogo($brand);
    $dark = sponsoringLogo($brand);
    $sponsor = app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput($light, ['logoDarkMediaId' => $dark]));

    app(DeleteSponsor::class)->handle($sponsor);

    expect(MediaUsage::withoutBrandScope()->whereIn('media_item_id', [$light, $dark])->exists())->toBeFalse();
});
