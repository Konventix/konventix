<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Identity\Models\User;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\BlockEditorSurface;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;
use Konventix\Resources\Blocks\PublicSeatplanBlock;
use Konventix\Resources\Data\PublicSeatplanEditorOptionsData;
use Konventix\Resources\Models\ResourceEventWindow;

/**
 * The public seat plan block (D-RES-07): registered by Resources, resolved
 * server-side from Resources' own plan and event-window rows, and owed the
 * listing rule `/shop` owes — a static page is addressed by no event, so a
 * draft, unlisted, archived or foreign event, or a plan that is not published,
 * resolves to `found: false` and renders nothing.
 *
 * `seatplanBlockScene()` and `seatplanBlockData()` live in tests/Helpers.php,
 * because the endpoint tests call them too.
 */
it('registers public-seatplan from Resources at boot, with an editor and the editor-context hook', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $registry = app(BlockRegistry::class);

    expect($registry->all())->toHaveKey('public-seatplan')
        ->and($registry->all()['public-seatplan'])->toBeInstanceOf(ResolvesBlockProps::class)
        ->and($registry->all()['public-seatplan']->module())->toBe('resources')
        ->and($registry->all()['public-seatplan']->component())->toBe('resources/blocks/PublicSeatplanBlock')
        ->and($registry->editable())->toHaveKey('public-seatplan');

    $block = new PublicSeatplanBlock;

    expect($block)->toBeInstanceOf(HasBlockEditor::class)
        ->and($block)->toBeInstanceOf(ProvidesEditorContext::class)
        ->and($block->label())->toBe('Public seat plan')
        ->and($block->editorComponent())->toBe('resources/blocks/editors/PublicSeatplanEditor')
        ->and($block->defaultData())->toBe([
            'eventId' => '',
            'planId' => '',
            'showLegend' => true,
            'showStations' => true,
            'showAnnotations' => true,
        ]);
});

it('is viewer-independent and offered only where the module is on', function (): void {
    $brand = $this->withBrand();
    $registry = app(BlockRegistry::class);

    expect(new PublicSeatplanBlock)->toBeInstanceOf(ViewerIndependent::class)
        ->and($registry->resolveActive('public-seatplan'))->toBeNull()
        ->and($registry->editable())->not->toHaveKey('public-seatplan');

    $this->activateModule('resources', $brand);

    expect($registry->resolveActive('public-seatplan'))->not->toBeNull()
        ->and($registry->editable())->toHaveKey('public-seatplan');
});

it('resolves a published plan of a listed event to its name and four addresses', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand);
    $scene['plan']->forceFill(['name' => 'Main hall', 'floor_label' => 'Ground floor'])->save();

    $props = (new PublicSeatplanBlock)->resolve(seatplanBlockData($scene['eventId'], $scene['plan']->id, ['showStations' => false]));

    $route = $scene['eventId'].'/'.$scene['plan']->id;

    expect($props)->toBe([
        'found' => true,
        'planName' => 'Main hall',
        'floorLabel' => 'Ground floor',
        'showLegend' => true,
        'showStations' => false,
        'showAnnotations' => true,
        'planUrl' => '/seatplans/'.$route,
        'occupancyUrl' => '/seatplans/'.$route.'/occupancy',
        'mineUrl' => '/my/seatplans/'.$route,
        'profileLinksUrl' => '/my/seatplans/'.$route.'/profile-links',
    ]);
});

it('resolves to the not-found shape for everything the public may not see', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);

    $draft = seatplanBlockScene($brand, listed: false);
    $unlisted = seatplanBlockScene($brand, listed: false);
    seatingListPublicly($unlisted['eventId'], $brand->getKey(), visibility: 'unlisted');
    $archived = seatplanBlockScene($brand);
    event(new EventArchived(eventId: $archived['eventId'], brandId: $brand->getKey(), archivedAt: now()->toIso8601String()));
    $unpublished = seatplanBlockScene($brand, published: false);
    $listed = seatplanBlockScene($brand);
    $other = seatplanBlockScene($brand);

    $cases = [
        'draft event' => [$draft['eventId'], $draft['plan']->id],
        'unlisted event' => [$unlisted['eventId'], $unlisted['plan']->id],
        'archived event' => [$archived['eventId'], $archived['plan']->id],
        'unpublished plan' => [$unpublished['eventId'], $unpublished['plan']->id],
        'unknown plan' => [$listed['eventId'], (string) Str::ulid()],
        'unknown event' => [(string) Str::ulid(), $listed['plan']->id],
        'plan of another event' => [$listed['eventId'], $other['plan']->id],
        'nothing chosen yet' => ['', ''],
    ];

    foreach ($cases as $case => [$eventId, $planId]) {
        $props = (new PublicSeatplanBlock)->resolve(seatplanBlockData($eventId, $planId));

        expect($props['found'])->toBeFalse($case)
            ->and($props['planName'])->toBeNull($case)
            ->and($props['planUrl'])->toBeNull($case)
            ->and($props['occupancyUrl'])->toBeNull($case);
    }
});

it('does not resolve a plan of another brand', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand);

    $otherBrand = Brand::factory()->withDomain('other-brand.test')->create();
    app(BrandContext::class)->set($otherBrand);

    $props = (new PublicSeatplanBlock)->resolve(seatplanBlockData($scene['eventId'], $scene['plan']->id));

    expect($props['found'])->toBeFalse();
});

it('lists an event once it is announced and drops it again when it is archived', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand, listed: false);
    $data = seatplanBlockData($scene['eventId'], $scene['plan']->id);

    expect((new PublicSeatplanBlock)->resolve($data)['found'])->toBeFalse();

    seatingListPublicly($scene['eventId'], $brand->getKey());

    expect((new PublicSeatplanBlock)->resolve($data)['found'])->toBeTrue();

    // A second transition out of draft does not move the first moment.
    $since = ResourceEventWindow::forEvent($brand->getKey(), $scene['eventId'])->public_since;
    $this->travel(5)->minutes();
    event(new EventAnnounced(eventId: $scene['eventId'], brandId: $brand->getKey(), announcedAt: now()->toIso8601String()));

    expect(ResourceEventWindow::forEvent($brand->getKey(), $scene['eventId'])->public_since->equalTo($since))->toBeTrue();

    event(new EventArchived(eventId: $scene['eventId'], brandId: $brand->getKey(), archivedAt: now()->toIso8601String()));

    expect((new PublicSeatplanBlock)->resolve($data)['found'])->toBeFalse();
});

it('offers the editor the brand\'s published plans, with whether their event is listed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $listed = seatplanBlockScene($brand);
    $draftEvent = seatplanBlockScene($brand, listed: false);
    seatplanBlockScene($brand, published: false);

    $options = (new PublicSeatplanBlock)->editorContext(new BlockEditorTarget($brand->getKey(), BlockEditorSurface::Page));

    expect($options)->toBeInstanceOf(PublicSeatplanEditorOptionsData::class)
        ->and($options->plans)->toHaveCount(2);

    $byPlan = collect($options->plans)->keyBy('id');

    expect($byPlan[$listed['plan']->id]->eventId)->toBe($listed['eventId'])
        ->and($byPlan[$listed['plan']->id]->eventListed)->toBeTrue()
        ->and($byPlan[$draftEvent['plan']->id]->eventListed)->toBeFalse();
});

it('offers an operator-wide footer column no plans', function (): void {
    $this->withBrand();

    expect((new PublicSeatplanBlock)->editorContext(new BlockEditorTarget(null, BlockEditorSurface::FooterColumn)))->toBeNull();
});

it('renders through the static-page pipeline with the same props for a guest and a signed-in viewer', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand);

    StaticPage::factory()->published()->create([
        'slug' => 'hall',
        'blocks' => [['type' => 'public-seatplan', 'data' => seatplanBlockData($scene['eventId'], $scene['plan']->id)]],
    ]);

    $expected = fn (AssertableInertia $page) => $page
        ->where('blocks.0.component', 'resources/blocks/PublicSeatplanBlock')
        ->where('blocks.0.props.found', true)
        ->where('blocks.0.props.planName', $scene['plan']->name)
        ->where('blocks.0.props.planUrl', '/seatplans/'.$scene['eventId'].'/'.$scene['plan']->id);

    $this->get('/pages/hall')->assertOk()->assertInertia($expected);

    $user = User::factory()->create();
    $this->actingAs($user)->get('/pages/hall')->assertOk()->assertInertia($expected);
});

it('shares one rendering between viewers, because the block reads nothing of the viewer', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatplanBlockScene($brand);
    $blocks = [['type' => 'public-seatplan', 'data' => seatplanBlockData($scene['eventId'], $scene['plan']->id)]];
    $renderer = app(BlockCompositionRenderer::class);

    $guest = $renderer->renderCached($brand->getKey(), $blocks);

    $this->actingAs(User::factory()->create());
    $member = $renderer->renderCached($brand->getKey(), $blocks);

    expect($member)->toBe($guest)
        ->and($guest[0]['props']['found'])->toBeTrue();
});

it('renders nothing for a block whose module is off for the brand', function (): void {
    $brand = $this->withBrand();
    $scene = seatplanBlockScene($brand);

    StaticPage::factory()->published()->create([
        'slug' => 'hall',
        'blocks' => [['type' => 'public-seatplan', 'data' => seatplanBlockData($scene['eventId'], $scene['plan']->id)]],
    ]);

    $this->get('/pages/hall')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('blocks', []));
});
