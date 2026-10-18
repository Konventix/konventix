<?php

declare(strict_types=1);

use Konventix\Faq\Queries\FaqEntriesQuery;
use Konventix\Platform\Models\Brand;

/**
 * The category filter of the Token API's entry list is part of the Query
 * (ADR-0015 "Reads"): the controller names a category reference, the Query
 * owns the subselect — and a reference never matches another brand's category.
 */
it('narrows the entries to the category with the given reference', function (): void {
    $brand = $this->withBrand();
    $wanted = faqCategory(['reference' => 'help:cat:1']);
    $other = faqCategory(['reference' => 'help:cat:2']);
    $inWanted = faqEntry($wanted);
    faqEntry($other);

    $ids = faqSystem()->query(FaqEntriesQuery::class, [$brand->getKey()], 'help:cat:1')->pluck('id')->all();

    expect($ids)->toBe([$inWanted->getKey()]);
});

it('reads every entry of the brands when no category is named', function (): void {
    $brand = $this->withBrand();
    faqEntry(faqCategory(['reference' => 'help:cat:1']));
    faqEntry(faqCategory(['reference' => 'help:cat:2']));

    expect(faqSystem()->query(FaqEntriesQuery::class, [$brand->getKey()])->count())->toBe(2);
});

it('never matches a category reference of another brand', function (): void {
    $brand = $this->withBrand();
    faqEntry(faqCategory(['reference' => 'help:cat:1']));
    $foreign = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'faq-query-foreign']);
    $this->withBrand($foreign);
    faqEntry(faqCategory(['reference' => 'help:cat:shared']));
    $this->withBrand($brand);

    expect(faqSystem()->query(FaqEntriesQuery::class, [$brand->getKey()], 'help:cat:shared')->count())->toBe(0);
});
