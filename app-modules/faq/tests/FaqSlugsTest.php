<?php

declare(strict_types=1);

use Konventix\Faq\Support\FaqSlugs;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('faq', $this->brand);
});

it('never leaves a double hyphen when a long base is cut for a suffix', function (): void {
    $base = str_repeat('a', 137).'-bc'; // 140 characters; the cut at 138 lands on the hyphen
    faqEntry(faqCategory(), ['slug' => $base]);

    $slug = app(FaqSlugs::class)->unique($base, (string) $this->brand->getKey());

    expect($slug)->not->toContain('--')->and(strlen($slug))->toBeLessThanOrEqual(140)->and($slug)->toEndWith('-2');
});
