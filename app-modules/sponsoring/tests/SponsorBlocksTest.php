<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\SaveStaticPage;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Data\UpdateStaticPageData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;
use Konventix\Sponsoring\Blocks\SponsorHeroBlock;
use Konventix\Sponsoring\Blocks\SponsorsBlock;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * Sponsoring's two page blocks (event sponsors design §5, D-SPO-06,
 * D-SPO-07): "Sponsors" (a picked, ordered list) and "Sponsor Hero" (one
 * sponsor, optional headline and text). A block has no event, so it shows
 * active sponsors only (D-SPO-04); what it stores must be sponsors of the
 * page's own brand; and where Sponsoring is off it renders nothing.
 */
it('registers both blocks and offers them to the editor only where Sponsoring is on', function (): void {
    $brand = $this->withBrand();
    $registry = app(BlockRegistry::class);

    expect($registry->all())->toHaveKeys(['sponsors', 'sponsor-hero'])
        ->and($registry->resolveActive('sponsors'))->toBeNull()
        ->and($registry->editable())->not->toHaveKey('sponsor-hero');

    $this->activateModule('sponsoring', $brand);

    expect($registry->editable())->toHaveKeys(['sponsors', 'sponsor-hero'])
        ->and((new SponsorsBlock)->component())->toBe('sponsoring/blocks/SponsorsBlock')
        ->and((new SponsorsBlock)->editorComponent())->toBe('sponsoring/blocks/editors/SponsorsEditor')
        ->and((new SponsorsBlock)->defaultData())->toBe(['sponsorIds' => [], 'heading' => null, 'logoSize' => 'small'])
        ->and((new SponsorHeroBlock)->component())->toBe('sponsoring/blocks/SponsorHeroBlock')
        ->and((new SponsorHeroBlock)->editorComponent())->toBe('sponsoring/blocks/editors/SponsorHeroEditor')
        ->and((new SponsorHeroBlock)->defaultData())->toBe(['sponsorId' => '', 'headline' => null, 'text' => null]);
});

it('resolves "Sponsors" to its active sponsors in the stored order, never another brand\'s', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');
    $a = Sponsor::factory()->create(['name' => 'A', 'url' => 'https://a.example', 'logo_media_id' => sponsoringLogo($brand)]);
    $b = Sponsor::factory()->create(['name' => 'B', 'logo_media_id' => sponsoringLogo($brand)]);
    $off = Sponsor::factory()->inactive()->create(['name' => 'Off', 'logo_media_id' => sponsoringLogo($brand)]);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-blocks-other']);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create(['name' => 'Foreign', 'logo_media_id' => sponsoringLogo($other)]);
    $this->withBrand($brand);

    $props = (new SponsorsBlock)->resolve(['sponsorIds' => [$b->id, $off->id, $foreign->id, $a->id], 'heading' => 'Thanks to', 'logoSize' => 'large']);

    expect($props['heading'])->toBe('Thanks to')
        ->and($props['logoSize'])->toBe('large')
        ->and(array_column($props['sponsors'], 'name'))->toBe(['B', 'A'])
        ->and($props['sponsors'][1]['url'])->toBe('https://a.example');

    // Nothing active left: an empty list, which the component renders as nothing.
    expect((new SponsorsBlock)->resolve(['sponsorIds' => [$off->id], 'heading' => null, 'logoSize' => 'small'])['sponsors'])->toBe([]);
});

it('resolves "Sponsor Hero" with its own text, else the sponsor\'s description, and hides an inactive sponsor', function (): void {
    $brand = $this->withBrand();
    Storage::fake('media');
    $sponsor = Sponsor::factory()->create(['name' => 'Hexatech', 'description' => 'Switches for the *LAN*.', 'logo_media_id' => sponsoringLogo($brand)]);
    $off = Sponsor::factory()->inactive()->create(['logo_media_id' => sponsoringLogo($brand)]);
    $hero = new SponsorHeroBlock;

    $own = $hero->resolve(['sponsorId' => $sponsor->id, 'headline' => 'Our network partner', 'text' => 'Thanks, **Hexatech**!']);
    $fallback = $hero->resolve(['sponsorId' => $sponsor->id, 'headline' => '   ', 'text' => null]);

    expect($own['found'])->toBeTrue()
        ->and($own['headline'])->toBe('Our network partner')
        ->and($own['textHtml'])->toBe("<p>Thanks, <strong>Hexatech</strong>!</p>\n")
        ->and($own['sponsor']['name'])->toBe('Hexatech')
        // A blank headline is none: the component falls back to the name.
        ->and($fallback['headline'])->toBeNull()
        ->and($fallback['textHtml'])->toBe("<p>Switches for the <em>LAN</em>.</p>\n")
        ->and($hero->resolve(['sponsorId' => $off->id, 'headline' => 'x', 'text' => null]))
        ->toBe(['found' => false, 'headline' => null, 'textHtml' => null, 'sponsor' => null])
        ->and($hero->resolve($hero->defaultData())['found'])->toBeFalse();
});

it('saves blocks naming this brand\'s sponsors, inactive ones included, and refuses another brand\'s', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $mine = Sponsor::factory()->create();
    $off = Sponsor::factory()->inactive()->create();

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-blocks-save-other']);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create();
    $this->withBrand($brand);

    $page = StaticPage::factory()->create(['title' => 'Partners', 'slug' => 'partners']);
    $save = fn (array $blocks): StaticPage => app(SaveStaticPage::class)->handle($page, UpdateStaticPageData::from([
        'title' => 'Partners',
        'slug' => 'partners',
        'published' => true,
        'blocks' => $blocks,
    ]));

    // Review Focus 5: a deactivated sponsor still saves — the rule is "a
    // sponsor of this brand" — and simply renders nothing.
    $save([
        ['type' => 'sponsors', 'data' => ['sponsorIds' => [$mine->id, $off->id], 'heading' => null, 'logoSize' => 'small']],
        ['type' => 'sponsor-hero', 'data' => ['sponsorId' => $off->id, 'headline' => null, 'text' => null]],
    ]);

    expect($page->refresh()->blocks[0]->data['sponsorIds'])->toBe([$mine->id, $off->id]);

    expect(fn () => $save([['type' => 'sponsors', 'data' => ['sponsorIds' => [$mine->id, $foreign->id], 'heading' => null, 'logoSize' => 'small']]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('blocks.0.data.sponsorIds.1'));

    expect(fn () => $save([['type' => 'sponsor-hero', 'data' => ['sponsorId' => $foreign->id, 'headline' => null, 'text' => null]]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('blocks.0.data.sponsorId'));

    expect(fn () => $save([['type' => 'sponsors', 'data' => ['sponsorIds' => [$mine->id, $mine->id], 'heading' => null, 'logoSize' => 'huge']]]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKeys(['blocks.0.data.sponsorIds.1', 'blocks.0.data.logoSize']));
});

it('renders nothing of a sponsor block on a brand with Sponsoring off', function (): void {
    $this->withBrand();
    $sponsor = Sponsor::factory()->create();

    $rendered = app(BlockCompositionRenderer::class)->render([
        ['type' => 'sponsors', 'data' => ['sponsorIds' => [$sponsor->id], 'heading' => null, 'logoSize' => 'small']],
        ['type' => 'sponsor-hero', 'data' => ['sponsorId' => $sponsor->id, 'headline' => null, 'text' => null]],
    ]);

    expect($rendered)->toBe([]);
});
