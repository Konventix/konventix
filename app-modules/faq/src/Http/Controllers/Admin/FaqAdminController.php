<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Faq\Actions\CreateFaqCategory;
use Konventix\Faq\Actions\DeleteFaqCategory;
use Konventix\Faq\Actions\ReorderFaqCategories;
use Konventix\Faq\Actions\UpdateFaqCategory;
use Konventix\Faq\Data\FaqCategoryEditData;
use Konventix\Faq\Data\FaqCategoryInput;
use Konventix\Faq\Data\FaqCategoryRowData;
use Konventix\Faq\Data\FaqEntryRowData;
use Konventix\Faq\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Providers\FaqServiceProvider;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Faq\Queries\FaqEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;

/**
 * Operator console: the help page's categories of the brands in scope.
 * Dispatcher-only (ADR-0015): reads go through `FaqCategoriesQuery` and
 * `FaqEntriesQuery`, writes through the FAQ Actions. A brand with FAQ off is
 * the console's "module not enabled" page, a brand out of scope a plain 404.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class FaqAdminController
{
    use ScopesToOperator;

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleSelection $selection): Response
    {
        $brandIds = $this->operatorBrandIds();
        // The Query first: it is the capability check, so 403 comes before the module's "not enabled" 404.
        $rows = $dispatcher->query(FaqCategoriesQuery::class, $brandIds);
        throw_if($brandIds === [], new ModuleInactiveInConsole(FaqServiceProvider::moduleName()));

        $brandId = $this->activeBrandId($request, $selection, $brandIds);

        $categories = $rows
            ->where('brand_id', $brandId)
            ->withCount(['entries' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->orderBy('position')->orderBy('id')
            ->get();

        return Inertia::render('admin/faq/Index', [
            'brand' => ['id' => $brandId, 'name' => app(ConsoleScope::class)->brandNames()[$brandId] ?? '—'],
            'brands' => array_values(array_filter(app(ConsoleScope::class)->brandOptions(), fn (array $brand): bool => in_array($brand['id'], $brandIds, true))),
            'categories' => $categories->map(static fn (FaqCategory $category): array => FaqCategoryRowData::ofModel($category)->toArray())->all(),
        ]);
    }

    public function create(Request $request, ActionDispatcher $dispatcher, ConsoleSelection $selection): Response
    {
        $this->requireManageEntries($dispatcher);

        $brandIds = $this->operatorBrandIds();
        throw_if($brandIds === [], new ModuleInactiveInConsole(FaqServiceProvider::moduleName()));

        $brandId = $this->activeBrandId($request, $selection, $brandIds);
        $this->ensureOperatorOwns($brandId);

        return Inertia::render('admin/faq/CategoryEdit', [
            'brand' => $this->brandProp($brandId),
            'category' => null,
            'entries' => [],
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->requireManageEntries($dispatcher);
        $brandId = (string) $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $this->ensureOperatorOwns($brandId);

        /** @var FaqCategory $category */
        $category = $dispatcher->dispatch(CreateFaqCategory::class, $brandId, FaqCategoryInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category created.')]);

        return to_route('admin.faq.categories.edit', $category->id);
    }

    public function edit(string $category, ActionDispatcher $dispatcher): Response
    {
        $model = $this->findCategory($dispatcher, $category);

        $entries = $dispatcher->query(FaqEntriesQuery::class, app(ConsoleScope::class)->brandIds())
            ->where('category_id', $model->id)
            ->orderBy('position')->orderBy('id')
            ->get();

        return Inertia::render('admin/faq/CategoryEdit', [
            'brand' => $this->brandProp($model->brand_id),
            'category' => FaqCategoryEditData::ofModel($model)->toArray(),
            'entries' => $entries->map(static fn (FaqEntry $entry): array => FaqEntryRowData::ofModel($entry)->toArray())->all(),
        ]);
    }

    public function update(Request $request, string $category, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findCategory($dispatcher, $category);

        $dispatcher->dispatch(UpdateFaqCategory::class, $model, FaqCategoryInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category saved.')]);

        return to_route('admin.faq.categories.edit', $model->id);
    }

    public function destroy(Request $request, string $category, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(DeleteFaqCategory::class, $this->findCategory($dispatcher, $category), $request->boolean('with_entries'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category deleted.')]);

        return to_route('admin.faq.index');
    }

    public function publish(string $category, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->setPublished($category, $dispatcher, true);
    }

    public function unpublish(string $category, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->setPublished($category, $dispatcher, false);
    }

    public function reorder(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->requireManageEntries($dispatcher);

        $data = $request->validate([
            'brand_id' => ['required', 'ulid', new VisibleBrand],
            'ids' => ['present', 'array'],
            'ids.*' => ['ulid'],
        ]);
        $this->ensureOperatorOwns($data['brand_id']);

        $dispatcher->dispatch(ReorderFaqCategories::class, $data['brand_id'], array_values($data['ids']));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Order saved.')]);

        return back();
    }

    private function setPublished(string $category, ActionDispatcher $dispatcher, bool $published): RedirectResponse
    {
        $model = $this->findCategory($dispatcher, $category);

        $dispatcher->dispatch(UpdateFaqCategory::class, $model, FaqCategoryInput::ofCategory($model, published: $published));

        Inertia::flash('toast', ['type' => 'success', 'message' => $published ? __('Category published.') : __('Category unpublished.')]);

        return back();
    }

    /**
     * The `brand` query parameter when it is a brand that runs FAQ, else the
     * console's selected brand, else the first one.
     *
     * @param  list<string>  $brandIds
     */
    private function activeBrandId(Request $request, ConsoleSelection $selection, array $brandIds): string
    {
        $requested = $request->query('brand');

        return match (true) {
            is_string($requested) && in_array($requested, $brandIds, true) => $requested,
            in_array($selection->brandId(), $brandIds, true) => (string) $selection->brandId(),
            default => $brandIds[0],
        };
    }

    /**
     * @return array{id: string, name: string}
     */
    private function brandProp(string $brandId): array
    {
        return ['id' => $brandId, 'name' => app(ConsoleScope::class)->brandNames()[$brandId] ?? '—'];
    }
}
