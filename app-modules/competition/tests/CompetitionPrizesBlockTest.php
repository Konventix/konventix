<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Blocks\CompetitionPrizesBlock;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Actions\SaveStaticPage;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Data\UpdateStaticPageData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The "Competition prizes" block (competition sponsors and prizes design §5,
 * D-CSP-09): one competition of the page's brand, an optional heading and a
 * switch for the competition's sponsors. It renders the competition page's
 * prize cards and sponsor row, nothing for an unpublished competition, and
 * nothing at all where Competition is off.
 */
function competitionPrizesBlockFixture(Brand $brand): array
{
    $eventId = competitionPublicEvent($brand->getKey());
    $competition = Competition::factory()->forEvent($eventId)->create(['name' => 'Main Cup', 'slug' => 'main-cup']);
    $sponsorId = (string) Str::ulid();
    competitionFakeSponsorDisplay(byCompetition: [$competition->id => [competitionSponsorDisplay($sponsorId, 'Hexatech')]]);
    app(SaveCompetitionPrizes::class)->handle($competition, competitionPrizes(['placement' => '1. Platz', 'prize' => 'Headset']));

    return [$competition, $eventId];
}

it('registers the block and offers it to the editor only where Competition is on', function (): void {
    $brand = $this->withBrand();
    $registry = app(BlockRegistry::class);

    expect($registry->all())->toHaveKey('competition-prizes')
        ->and($registry->resolveActive('competition-prizes'))->toBeNull();

    $this->activateModule('competition', $brand);

    $block = new CompetitionPrizesBlock;

    expect($registry->editable())->toHaveKey('competition-prizes')
        ->and($block->component())->toBe('competition/blocks/CompetitionPrizesBlock')
        ->and($block->editorComponent())->toBe('competition/blocks/editors/CompetitionPrizesEditor')
        ->and($block->defaultData())->toBe(['competitionId' => '', 'heading' => null, 'showSponsors' => true]);
});

it('resolves to the competition\'s prize cards, its sponsors unless switched off, and a link to its page', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition, $eventId] = competitionPrizesBlockFixture($brand);
    $block = new CompetitionPrizesBlock;

    $props = $block->resolve(['competitionId' => $competition->id, 'heading' => '  Zu gewinnen  ', 'showSponsors' => true]);

    expect($props['heading'])->toBe('Zu gewinnen')
        ->and($props['competitionName'])->toBe('Main Cup')
        ->and($props['competitionUrl'])->toBe('/events/event-'.strtolower($eventId).'/tournaments/main-cup')
        ->and(array_column($props['prizes'], 'prize'))->toBe(['Headset'])
        ->and(array_column($props['sponsors'], 'name'))->toBe(['Hexatech'])
        ->and($block->resolve(['competitionId' => $competition->id, 'heading' => '   ', 'showSponsors' => false]))
        ->toMatchArray(['heading' => null, 'sponsors' => []]);
});

it('renders nothing for an unpublished, unknown or odd competition', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition] = competitionPrizesBlockFixture($brand);
    $block = new CompetitionPrizesBlock;
    $empty = ['heading' => null, 'competitionName' => null, 'competitionUrl' => null, 'prizes' => [], 'sponsors' => []];

    $competition->forceFill(['status' => 'draft', 'published_at' => null])->save();

    expect($block->resolve(['competitionId' => $competition->id, 'heading' => 'X', 'showSponsors' => true]))->toBe($empty)
        ->and($block->resolve(['competitionId' => (string) Str::ulid()]))->toBe($empty)
        ->and($block->resolve(['competitionId' => ['not', 'a', 'string'], 'showSponsors' => 'yes']))->toBe($empty)
        ->and($block->resolve([]))->toBe($empty);
});

it('renders the empty shape for a competition of another brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition] = competitionPrizesBlockFixture($brand);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'cmp-block-resolve-other']);
    $this->withBrand($other);
    $this->activateModule('competition', $other);

    expect((new CompetitionPrizesBlock)->resolve(['competitionId' => $competition->id, 'heading' => 'X', 'showSponsors' => true]))
        ->toBe(['heading' => null, 'competitionName' => null, 'competitionUrl' => null, 'prizes' => [], 'sponsors' => []]);
});

it('saves a block naming a competition of the page\'s brand and refuses another brand\'s', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition] = competitionPrizesBlockFixture($brand);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'cmp-block-other']);
    $this->withBrand($other);
    $foreign = Competition::factory()->create();
    $this->withBrand($brand);
    $page = StaticPage::factory()->create(['title' => 'Preise', 'slug' => 'preise']);
    $save = fn (array $data): StaticPage => app(SaveStaticPage::class)->handle($page, UpdateStaticPageData::from([
        'title' => 'Preise',
        'slug' => 'preise',
        'published' => true,
        'blocks' => [['type' => 'competition-prizes', 'data' => $data]],
    ]));

    $save(['competitionId' => $competition->id, 'heading' => null, 'showSponsors' => false]);
    expect($page->refresh()->blocks[0]->data['competitionId'])->toBe($competition->id);

    expect(fn () => $save(['competitionId' => $foreign->id, 'heading' => null, 'showSponsors' => true]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('blocks.0.data.competitionId'));
    expect(fn () => $save(['competitionId' => '', 'heading' => str_repeat('x', 121), 'showSponsors' => true]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKeys(['blocks.0.data.competitionId', 'blocks.0.data.heading']));
});

it('renders nothing of the block on a brand with Competition off', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition] = competitionPrizesBlockFixture($brand);
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));

    expect(app(BlockCompositionRenderer::class)->render([
        ['type' => 'competition-prizes', 'data' => ['competitionId' => $competition->id, 'heading' => null, 'showSponsors' => true]],
    ]))->toBe([]);
});

it('lists the brand\'s competitions to a page editor and refuses anyone else', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$competition] = competitionPrizesBlockFixture($brand);
    Competition::factory()->forEvent($competition->event_id)->unpublished()->create(['name' => 'A Draft', 'slug' => 'a-draft']);
    [$operator, $editor] = competitionOperator(['platform.access-admin', 'platform.manage-static-pages']);
    $stranger = brandConsoleUser($brand, ['platform.access-admin']);
    $base = "http://{$operator->admin_host}/admin/competitions/choices";

    $this->actingAs($editor)->getJson("{$base}?brand={$brand->getKey()}")
        ->assertOk()
        ->assertJsonCount(2)
        ->assertJsonPath('0.name', 'A Draft')
        ->assertJsonPath('0.status', 'draft')
        ->assertJsonPath('1.name', 'Main Cup')
        ->assertJsonPath('1.status', 'published');

    $this->actingAs($editor)->getJson($base)->assertOk()->assertExactJson([]);
    $this->actingAs($stranger)->getJson("{$base}?brand={$brand->getKey()}")->assertForbidden();
});
