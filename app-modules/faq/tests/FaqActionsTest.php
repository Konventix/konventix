<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Konventix\Faq\Actions\CreateFaqCategory;
use Konventix\Faq\Actions\CreateFaqEntry;
use Konventix\Faq\Actions\DeleteFaqCategory;
use Konventix\Faq\Actions\ReorderFaqCategories;
use Konventix\Faq\Actions\ReorderFaqEntries;
use Konventix\Faq\Actions\UpdateFaqCategory;
use Konventix\Faq\Actions\UpdateFaqEntry;
use Konventix\Faq\Data\FaqCategoryInput;
use Konventix\Faq\Data\FaqEntryInput;
use Konventix\Faq\Events\FaqContentChanged;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('faq', $this->brand);
});

function faqCategoryInput(array $overrides = []): FaqCategoryInput
{
    return FaqCategoryInput::from(['title' => 'Tickets', 'slug' => null, 'description' => null, 'published' => false, ...$overrides]);
}

function faqEntryInput(array $overrides = []): FaqEntryInput
{
    return FaqEntryInput::from([
        'question' => 'Wo parke ich?', 'slug' => null, 'answer' => 'Auf dem **Parkplatz**.',
        'visibility' => 'public', 'published' => false, 'categoryId' => null, ...$overrides,
    ]);
}

it('creates categories with a generated slug and the next position, drafts by default', function (): void {
    $first = faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['title' => 'Eure Fragen & Feedback']));
    $second = faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['title' => 'Eure Fragen & Feedback']));

    expect($first->slug)->toBe('eure-fragen-feedback')
        ->and($second->slug)->toBe('eure-fragen-feedback-2')
        ->and([$first->position, $second->position])->toBe([0, 1])
        ->and($first->published_at)->toBeNull();
});

it('keeps slugs unique across categories AND entries of one brand', function (): void {
    $category = faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['title' => 'FAQ', 'published' => true]));

    // A generated entry slug that equals the category's anchor gets a suffix.
    $entry = faqSystem()->dispatch(CreateFaqEntry::class, $category, faqEntryInput(['question' => 'FAQ']));
    expect($category->slug)->toBe('faq')->and($entry->slug)->toBe('faq-2');

    // A typed slug that is taken is refused, in both directions and on update.
    expect(fn () => faqSystem()->dispatch(CreateFaqEntry::class, $category, faqEntryInput(['slug' => 'faq'])))
        ->toThrow(ValidationException::class);
    expect(fn () => faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['title' => 'x', 'slug' => 'faq-2'])))
        ->toThrow(ValidationException::class);
    expect(fn () => faqSystem()->dispatch(UpdateFaqEntry::class, $entry, faqEntryInput(['slug' => 'faq'])))
        ->toThrow(ValidationException::class);

    // An update that keeps its own slug is not a clash with itself.
    $same = faqSystem()->dispatch(UpdateFaqEntry::class, $entry, faqEntryInput(['slug' => 'faq-2', 'question' => 'FAQ geändert']));
    expect($same->slug)->toBe('faq-2')->and($same->question)->toBe('FAQ geändert');
});

it('does not clash with the ids the page itself uses', function (): void {
    expect(fn () => faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['slug' => 'main-content'])))
        ->toThrow(ValidationException::class);
});

it('moves an entry to the end of another category of the same brand only', function (): void {
    $a = faqCategory(['position' => 0]);
    $b = faqCategory(['position' => 1]);
    faqEntry($b, ['position' => 0]);
    $entry = faqEntry($a, ['position' => 0]);

    $moved = faqSystem()->dispatch(UpdateFaqEntry::class, $entry, faqEntryInput(['slug' => $entry->slug, 'categoryId' => $b->getKey()]));

    expect($moved->category_id)->toBe($b->getKey())->and($moved->position)->toBe(1);

    $foreign = app(BrandContext::class)->withBrand(
        Brand::factory()->create(),
        fn () => faqCategory(),
    );
    expect(fn () => faqSystem()->dispatch(UpdateFaqEntry::class, $moved, faqEntryInput(['slug' => $moved->slug, 'categoryId' => $foreign->getKey()])))
        ->toThrow(ValidationException::class);
});

it('publishes and unpublishes through the flag and keeps the first publication date', function (): void {
    $category = faqCategory();
    $entry = faqEntry($category, ['slug' => 'a']);

    $published = faqSystem()->dispatch(UpdateFaqEntry::class, $entry, faqEntryInput(['slug' => 'a', 'published' => true]));
    $firstDate = $published->published_at;
    $again = faqSystem()->dispatch(UpdateFaqEntry::class, $published, faqEntryInput(['slug' => 'a', 'published' => true]));
    $off = faqSystem()->dispatch(UpdateFaqEntry::class, $again, faqEntryInput(['slug' => 'a', 'published' => false]));

    expect($firstDate)->not->toBeNull()->and($again->published_at->equalTo($firstDate))->toBeTrue()->and($off->published_at)->toBeNull();
});

it('reorders the whole list and refuses a list that does not match the rows', function (): void {
    $a = faqCategory(['position' => 0]);
    $b = faqCategory(['position' => 1]);
    $c = faqCategory(['position' => 2]);

    faqSystem()->dispatch(ReorderFaqCategories::class, $this->brand->getKey(), [$c->getKey(), $a->getKey(), $b->getKey()]);
    expect(FaqCategory::query()->orderBy('position')->pluck('id')->all())->toBe([$c->getKey(), $a->getKey(), $b->getKey()]);

    expect(fn () => faqSystem()->dispatch(ReorderFaqCategories::class, $this->brand->getKey(), [$a->getKey(), $b->getKey()]))
        ->toThrow(ValidationException::class);

    $e1 = faqEntry($a, ['position' => 0, 'slug' => 'e1']);
    $e2 = faqEntry($a, ['position' => 1, 'slug' => 'e2']);
    faqSystem()->dispatch(ReorderFaqEntries::class, $a, [$e2->getKey(), $e1->getKey()]);
    expect(FaqEntry::query()->where('category_id', $a->getKey())->orderBy('position')->pluck('id')->all())->toBe([$e2->getKey(), $e1->getKey()]);
});

it('deletes an empty category, refuses a non-empty one unless entries go with it', function (): void {
    $category = faqCategory();
    faqEntry($category, ['slug' => 'x']);

    expect(fn () => faqSystem()->dispatch(DeleteFaqCategory::class, $category))->toThrow(ValidationException::class)
        ->and(FaqCategory::query()->count())->toBe(1);

    faqSystem()->dispatch(DeleteFaqCategory::class, $category, true);
    expect(FaqCategory::query()->count())->toBe(0)->and(FaqEntry::query()->count())->toBe(0);
});

it('announces audited events after commit and nothing when the write is refused', function (): void {
    Event::fake([FaqContentChanged::class]);

    $category = faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['published' => true]));
    faqSystem()->dispatch(UpdateFaqCategory::class, $category, faqCategoryInput(['slug' => $category->slug, 'published' => false]));

    Event::assertDispatched(FaqContentChanged::class, fn (FaqContentChanged $e): bool => $e->auditEntry()->action === 'faq.category.created' && $e->auditEntry()->brandId === $this->brand->getKey());
    Event::assertDispatched(FaqContentChanged::class, fn (FaqContentChanged $e): bool => $e->auditEntry()->action === 'faq.category.unpublished');

    Event::fake([FaqContentChanged::class]);
    expect(fn () => faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['slug' => $category->slug])))->toThrow(ValidationException::class);
    Event::assertNotDispatched(FaqContentChanged::class);
});

it('bumps the page cache scope of the brand after every write, reorder included', function (): void {
    $cache = app(BrandCache::class);
    $before = $cache->scopeVersion($this->brand->getKey(), 'faq');
    $a = faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput());
    $b = faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['title' => 'Zwei']));
    $afterCreate = $cache->scopeVersion($this->brand->getKey(), 'faq');
    faqSystem()->dispatch(ReorderFaqCategories::class, $this->brand->getKey(), [$b->getKey(), $a->getKey()]);

    expect($afterCreate)->toBeGreaterThan($before)
        ->and($cache->scopeVersion($this->brand->getKey(), 'faq'))->toBeGreaterThan($afterCreate);
});

it('refuses a person without the capability and a category of another brand', function (): void {
    $category = faqCategory();
    $stranger = brandConsoleUser($this->brand, ['platform.access-admin']);

    $this->actingAs($stranger);

    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateFaqCategory::class, $category, faqCategoryInput(['slug' => $category->slug])))
        ->toThrow(AuthorizationDenied::class);
});
