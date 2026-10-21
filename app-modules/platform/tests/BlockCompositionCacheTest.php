<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Konventix\Identity\Models\User;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Caching\GuestPageCache;
use Konventix\Platform\Models\StaticPage;

$text = fn (string $body): array => [['type' => 'text', 'data' => ['heading' => null, 'body' => $body]]];

it('renders a page once per window and picks up an edit at once', function () use ($text): void {
    $brand = $this->withBrand();
    $page = StaticPage::factory()->published()->create(['slug' => 'about', 'blocks' => $text('one')]);
    $renderer = app(BlockCompositionRenderer::class);

    expect($renderer->renderCached($brand->getKey(), $page->blocks->toArray())[0]['props']['body'])->toBe('one');

    $queries = queryBudgetQueries(fn () => $renderer->renderCached($brand->getKey(), $page->blocks->toArray()));
    expect($queries)->toBe([]);

    $page->update(['blocks' => $text('two')]);
    expect($renderer->renderCached($brand->getKey(), $page->fresh()->blocks->toArray())[0]['props']['body'])->toBe('two');
});

it('keys the composition by locale', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('content', $brand);
    $blocks = [['type' => 'latest-news', 'data' => ['heading' => null, 'limit' => 3]]];
    $renderer = app(BlockCompositionRenderer::class);
    $contentReads = fn (): int => count(array_filter(
        queryBudgetQueries(fn () => $renderer->renderCached($brand->getKey(), $blocks)),
        fn (string $q): bool => str_contains($q, '"content_entries"'),
    ));

    expect($contentReads())->toBe(1)->and($contentReads())->toBe(0);

    app()->setLocale('de');

    expect($contentReads())->toBe(1)->and($contentReads())->toBe(0);
});

/**
 * The eleven keys `BlockCompositionRenderer::VIEWER_INDEPENDENT` listed until
 * D-PLT-15 moved the declaration onto each type (`ViewerIndependent`): none
 * of them may quietly start rendering live, nor a gallery start being shared.
 */
it('keeps every block type the old allow-list named viewer-independent, and no gallery block', function (): void {
    $types = app(BlockRegistry::class)->all();

    foreach (['hero', 'text', 'cards', 'social-links', 'latest-news', 'countdown', 'event-hero', 'sponsors', 'sponsor-hero', 'competition-prizes', 'tickets-for-event'] as $key) {
        expect($types)->toHaveKey($key)
            ->and($types[$key])->toBeInstanceOf(ViewerIndependent::class);
    }

    foreach (['gallery-slider', 'galleries'] as $key) {
        expect($types)->toHaveKey($key)
            ->and($types[$key])->not->toBeInstanceOf(ViewerIndependent::class);
    }
});

it('shares only what a type declares viewer-independent and resolves everything else per request', function (): void {
    $brand = $this->withBrand();
    $shared = blockCacheProbe('probe-shared', viewerIndependent: true);
    $live = blockCacheProbe('probe-live', viewerIndependent: false);
    $blocks = [['type' => 'probe-shared', 'data' => []], ['type' => 'probe-live', 'data' => []]];
    $renderer = app(BlockCompositionRenderer::class);

    $first = $renderer->renderCached($brand->getKey(), $blocks);
    $second = $renderer->renderCached($brand->getKey(), $blocks);

    expect(array_column($first, 'key'))->toBe(['probe-shared', 'probe-live'])
        ->and($second[0])->toBe($first[0])
        ->and($second[1]['props']['body'])->toBe('probe-live #2')
        ->and($shared->resolved)->toBe(1)
        ->and($live->resolved)->toBe(2);
});

it('tells the guest page cache how long a limiting block stays true, counting down on a hit', function (): void {
    // Frozen, so a second boundary between a write and its check cannot shift a TTL.
    $this->freezeTime();
    $brand = $this->withBrand();
    blockCacheProbe('probe-limited', viewerIndependent: true, limit: 20);
    $blocks = [['type' => 'probe-limited', 'data' => []]];
    $renderer = app(BlockCompositionRenderer::class);

    app()->instance('request', Request::create('/'));
    $renderer->renderCached($brand->getKey(), $blocks);
    expect(GuestPageCache::ttlLimit(request()))->toBe(20);

    // A hit five seconds later: the shared rendering has fifteen seconds left.
    $this->travel(5)->seconds();
    app()->instance('request', Request::create('/'));
    $renderer->renderCached($brand->getKey(), $blocks);
    expect(GuestPageCache::ttlLimit(request()))->toBe(15);
});

it('limits the guest page cache by a live block too, and not at all without a limiting block', function (): void {
    $this->freezeTime();
    $brand = $this->withBrand();
    blockCacheProbe('probe-live-limited', viewerIndependent: false, limit: 7);
    blockCacheProbe('probe-plain', viewerIndependent: true);
    $renderer = app(BlockCompositionRenderer::class);

    app()->instance('request', Request::create('/'));
    $renderer->renderCached($brand->getKey(), [['type' => 'probe-plain', 'data' => []], ['type' => 'probe-live-limited', 'data' => []]]);
    expect(GuestPageCache::ttlLimit(request()))->toBe(7);

    app()->instance('request', Request::create('/'));
    $renderer->renderCached($brand->getKey(), [['type' => 'probe-plain', 'data' => []]]);
    expect(GuestPageCache::ttlLimit(request()))->toBeNull();
});

it('serves the signed-in footer from the same cache as a guest', function (): void {
    $this->withBrand();
    $this->get('/')->assertOk();
    $user = User::factory()->create();
    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get('/')->assertOk());

    expect(count(array_filter($queries, fn (string $q): bool => str_contains($q, '"footer_columns"'))))->toBeLessThanOrEqual(1);
});
