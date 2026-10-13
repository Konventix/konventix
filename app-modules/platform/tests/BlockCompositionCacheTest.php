<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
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

it('lists no viewer-dependent block type as cacheable', function (): void {
    expect(BlockCompositionRenderer::VIEWER_INDEPENDENT)->not->toContain('gallery-slider', 'galleries');
});

it('serves the signed-in footer from the same cache as a guest', function (): void {
    $this->withBrand();
    $this->get('/')->assertOk();
    $user = User::factory()->create();
    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get('/')->assertOk());

    expect(count(array_filter($queries, fn (string $q): bool => str_contains($q, '"footer_columns"'))))->toBeLessThanOrEqual(1);
});
