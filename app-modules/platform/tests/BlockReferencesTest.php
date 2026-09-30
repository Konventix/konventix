<?php

declare(strict_types=1);

use Konventix\Platform\Blocks\BlockReferences;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;

/**
 * Platform's answer to "which pages still use this?" for a module that owns
 * what its blocks point at — Sponsoring's delete guard is the first
 * (event sponsors design D-SPO-05). Platform never learns what the value
 * means: it matches the exact string anywhere in the data of blocks of the
 * named types. The block types here are invented; nothing is registered.
 */
it('names the pages whose blocks of the given types hold the value, at any depth, by title', function (): void {
    $brand = $this->withBrand();
    $target = '01JBLOCKREFTARGET000000000';
    $other = '01JBLOCKREFOTHER0000000000';

    StaticPage::factory()->create(['title' => 'Partners', 'blocks' => [
        ['type' => 'text', 'data' => ['heading' => null, 'body' => 'Our partners']],
        ['type' => 'probe-list', 'data' => ['thingIds' => [$other, $target]]],
    ]]);
    StaticPage::factory()->create(['title' => 'About', 'blocks' => [
        ['type' => 'probe-single', 'data' => ['thingId' => $target]],
    ]]);
    // The value under a type nobody asked about, another value, no blocks.
    StaticPage::factory()->create(['title' => 'Elsewhere', 'blocks' => [['type' => 'text', 'data' => ['heading' => null, 'body' => $target]]]]);
    StaticPage::factory()->create(['title' => 'Unrelated', 'blocks' => [['type' => 'probe-single', 'data' => ['thingId' => $other]]]]);
    StaticPage::factory()->create(['title' => 'Empty']);

    $found = app(BlockReferences::class)->pagesReferencing((string) $brand->getKey(), ['probe-single', 'probe-list'], $target);

    // Derivation: by title — About, Partners; Elsewhere holds the value only
    // under `text`, which was not asked for.
    expect(array_column($found, 'title'))->toBe(['About', 'Partners'])
        ->and(array_keys($found[0]))->toBe(['id', 'title', 'slug']);
});

it('matches the exact string only, not a longer value containing it', function (): void {
    $brand = $this->withBrand();

    StaticPage::factory()->create(['title' => 'Longer', 'blocks' => [['type' => 'probe-single', 'data' => ['thingId' => 'abc-123']]]]);
    StaticPage::factory()->create(['title' => 'Exact', 'blocks' => [['type' => 'probe-single', 'data' => ['thingId' => 'abc']]]]);

    // Derivation: 'abc-123' contains 'abc' as a substring but is not equal to it.
    $found = app(BlockReferences::class)->pagesReferencing((string) $brand->getKey(), ['probe-single'], 'abc');

    expect(array_column($found, 'title'))->toBe(['Exact']);
});

it('looks at the named brand only', function (): void {
    $home = $this->withBrand();
    $target = '01JBLOCKREFTARGET000000000';

    $other = Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'block-refs-other']);
    $this->withBrand($other);
    StaticPage::factory()->create(['title' => 'Theirs', 'blocks' => [['type' => 'probe-single', 'data' => ['thingId' => $target]]]]);
    $this->withBrand($home);

    $references = app(BlockReferences::class);

    expect($references->pagesReferencing((string) $home->getKey(), ['probe-single'], $target))->toBe([])
        ->and(array_column($references->pagesReferencing((string) $other->getKey(), ['probe-single'], $target), 'title'))->toBe(['Theirs']);
});

it('counts a draft page and finds a value that cannot be narrowed in SQL', function (): void {
    $brand = $this->withBrand();

    StaticPage::factory()->create(['title' => 'Draft', 'published_at' => null, 'blocks' => [['type' => 'probe-single', 'data' => ['thingId' => 'a-b']]]]);
    // A value with a slash and a non-ASCII letter is escaped differently by
    // encoders, so the prefilter is skipped and the PHP walk decides alone.
    StaticPage::factory()->create(['title' => 'Odd', 'blocks' => [['type' => 'probe-list', 'data' => ['nested' => ['deeper' => ['é/x']]]]]]);

    $references = app(BlockReferences::class);

    expect(array_column($references->pagesReferencing((string) $brand->getKey(), ['probe-single'], 'a-b'), 'title'))->toBe(['Draft'])
        ->and(array_column($references->pagesReferencing((string) $brand->getKey(), ['probe-list'], 'é/x'), 'title'))->toBe(['Odd']);
});
