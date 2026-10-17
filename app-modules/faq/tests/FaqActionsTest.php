<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Konventix\Faq\Actions\CreateFaqCategory;
use Konventix\Faq\Actions\CreateFaqEntry;
use Konventix\Faq\Actions\DeleteFaqCategory;
use Konventix\Faq\Actions\DeleteFaqEntry;
use Konventix\Faq\Actions\ReorderFaqCategories;
use Konventix\Faq\Actions\ReorderFaqEntries;
use Konventix\Faq\Actions\UpdateFaqCategory;
use Konventix\Faq\Actions\UpdateFaqEntry;
use Konventix\Faq\Events\FaqContentChanged;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('faq', $this->brand);
});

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

it('refuses a person who holds the access but not the FAQ capability', function (): void {
    $category = faqCategory();
    $stranger = brandConsoleUser($this->brand, ['platform.access-admin']);

    $this->actingAs($stranger);

    expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateFaqCategory::class, $category, faqCategoryInput(['slug' => $category->slug])))
        ->toThrow(AuthorizationDenied::class);
});

it('refuses rows of a brand outside the console scope and of a brand with the module off', function (): void {
    $other = Brand::factory()->create(['operator_id' => $this->brand->operator_id]);
    $foreign = Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
    $this->activateModule('faq', $foreign);

    $own = faqCategory();
    $ownEntry = faqEntry($own);
    $moduleOff = app(BrandContext::class)->withBrand($other, fn () => faqCategory(['slug' => 'aus']));
    $outside = app(BrandContext::class)->withBrand($foreign, fn () => faqCategory(['slug' => 'fremd']));
    $outsideEntry = app(BrandContext::class)->withBrand($foreign, fn () => faqEntry($outside, ['slug' => 'fremde-frage']));

    // A person with the FAQ capability at operator scope, scope resolved as the console middleware would.
    [$operator, $admin] = faqConsoleOperator($this->brand);
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    $dispatcher = app(ActionDispatcher::class);

    // In scope with the module on: passes.
    $dispatcher->dispatch(UpdateFaqCategory::class, $own, faqCategoryInput(['title' => 'Neu', 'slug' => $own->slug]));
    expect($own->fresh()->title)->toBe('Neu');

    // In the operator's scope but the module is off for that brand.
    expect(fn () => $dispatcher->dispatch(UpdateFaqCategory::class, $moduleOff, faqCategoryInput(['slug' => 'aus'])))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(DeleteFaqCategory::class, $moduleOff, true))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(CreateFaqCategory::class, $other->getKey(), faqCategoryInput()))->toThrow(AuthorizationDenied::class);

    // A brand of another operator is not in the scope at all: the dispatcher answers 404 before any capability check.
    expect(fn () => $dispatcher->dispatch(UpdateFaqCategory::class, $outside, faqCategoryInput(['slug' => 'fremd'])))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(UpdateFaqEntry::class, $outsideEntry, faqEntryInput(['slug' => 'fremde-frage'])))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(ReorderFaqEntries::class, $outside, [$outsideEntry->getKey()]))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $dispatcher->dispatch(CreateFaqEntry::class, $outside, faqEntryInput()))->toThrow(ModelNotFoundException::class);

    expect($moduleOff->fresh()->title)->not->toBe('Neu')
        ->and(FaqCategory::withoutBrandScope()->whereKey($outside->getKey())->exists())->toBeTrue()
        ->and($ownEntry->fresh())->not->toBeNull();
});

it('refuses a brand user a brand outside their resolved reach', function (): void {
    $other = Brand::factory()->create(['operator_id' => $this->brand->operator_id]);
    $this->activateModule('faq', $other);
    $category = app(BrandContext::class)->withBrand($other, fn () => faqCategory(['slug' => 'zweite']));
    $own = faqCategory();

    $user = brandConsoleUser($this->brand, ['platform.access-admin', 'faq.manage-entries']);
    $scope = app(ConsoleScope::class);
    $scope->resolve(Operator::query()->findOrFail($this->brand->operator_id), $user);
    $scope->activate((string) $this->brand->getKey());
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($this->brand->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($user->fresh());

    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->dispatch(UpdateFaqCategory::class, $category, faqCategoryInput(['slug' => 'zweite'])))->toThrow(ModelNotFoundException::class);
    $dispatcher->dispatch(UpdateFaqCategory::class, $own, faqCategoryInput(['title' => 'Eigen', 'slug' => $own->slug]));
    expect($own->fresh()->title)->toBe('Eigen');
});

it('refuses a typed slug of the reserved Inertia root id', function (): void {
    expect(fn () => faqSystem()->dispatch(CreateFaqCategory::class, $this->brand->getKey(), faqCategoryInput(['slug' => 'app'])))
        ->toThrow(ValidationException::class);
});

it('audits every entry a category deletion removes, the entries before the category', function (): void {
    $category = faqCategory();
    faqEntry($category, ['slug' => 'e1']);
    faqEntry($category, ['slug' => 'e2', 'position' => 1]);

    Event::fake([FaqContentChanged::class]);
    faqSystem()->dispatch(DeleteFaqCategory::class, $category, true);

    $actions = [];
    Event::assertDispatched(FaqContentChanged::class, function (FaqContentChanged $e) use (&$actions): bool {
        $actions[] = $e->auditEntry()->action;

        return true;
    });

    expect($actions)->toBe(['faq.entry.deleted', 'faq.entry.deleted', 'faq.category.deleted']);
});

it('deletes an entry and announces it', function (): void {
    $entry = faqEntry(faqCategory(), ['slug' => 'weg']);

    Event::fake([FaqContentChanged::class]);
    faqSystem()->dispatch(DeleteFaqEntry::class, $entry);

    expect(FaqEntry::query()->count())->toBe(0);
    Event::assertDispatched(FaqContentChanged::class, fn (FaqContentChanged $e): bool => $e->auditEntry()->action === 'faq.entry.deleted');
});

it('refuses an entry for a category deleted meanwhile with a 422 on categoryId', function (): void {
    $category = faqCategory();
    $other = faqCategory(['slug' => 'other']);
    $entry = faqEntry($other, ['slug' => 'wandert']);
    $stale = FaqCategory::query()->findOrFail($category->getKey());
    FaqCategory::query()->whereKey($category->getKey())->delete();

    $thrown = null;

    try {
        faqSystem()->dispatch(CreateFaqEntry::class, $stale, faqEntryInput());
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)->and($thrown->errors())->toHaveKey('categoryId');

    $thrown = null;

    try {
        faqSystem()->dispatch(UpdateFaqEntry::class, $entry, faqEntryInput(['slug' => 'wandert', 'categoryId' => $category->getKey()]));
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ValidationException::class)->and($thrown->errors())->toHaveKey('categoryId')
        ->and($thrown->errors()['categoryId'][0])->toBe('This category was deleted meanwhile. Reload the page and try again.')
        ->and($entry->refresh()->category_id)->toBe($other->getKey());
});

it('refuses a reorder list with a foreign id at the same length and one with a duplicate id', function (): void {
    $category = faqCategory();
    $a = faqEntry($category, ['slug' => 'a', 'position' => 0]);
    faqEntry($category, ['slug' => 'b', 'position' => 1]);
    $foreign = faqEntry(faqCategory(['slug' => 'x']), ['slug' => 'c']);

    foreach ([[$a->getKey(), $foreign->getKey()], [$a->getKey(), $a->getKey()]] as $ids) {
        $thrown = null;

        try {
            faqSystem()->dispatch(ReorderFaqEntries::class, $category, $ids);
        } catch (ValidationException $e) {
            $thrown = $e;
        }

        expect($thrown?->errors()['ids'][0] ?? null)->toContain('The list changed meanwhile');
    }
});
