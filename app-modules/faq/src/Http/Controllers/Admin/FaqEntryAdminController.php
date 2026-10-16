<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Faq\Actions\CreateFaqEntry;
use Konventix\Faq\Actions\DeleteFaqEntry;
use Konventix\Faq\Actions\ReorderFaqEntries;
use Konventix\Faq\Actions\UpdateFaqEntry;
use Konventix\Faq\Data\FaqEntryEditData;
use Konventix\Faq\Data\FaqEntryInput;
use Konventix\Faq\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the questions of a category. Same rules as
 * `FaqAdminController` (Queries for reads, Actions for writes, 404 outside
 * the console scope).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class FaqEntryAdminController
{
    use ScopesToOperator;

    public function create(Request $request, string $category, ActionDispatcher $dispatcher): Response
    {
        $model = $this->findCategory($dispatcher, $category);

        return $this->page($request, $dispatcher, $model, null);
    }

    public function store(Request $request, string $category, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findCategory($dispatcher, $category);

        /** @var FaqEntry $entry */
        $entry = $dispatcher->dispatch(CreateFaqEntry::class, $model, FaqEntryInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Question created.')]);

        return to_route('admin.faq.entries.edit', $entry->id);
    }

    public function edit(Request $request, string $entry, ActionDispatcher $dispatcher): Response
    {
        $model = $this->findEntry($dispatcher, $entry);

        return $this->page($request, $dispatcher, $this->findCategory($dispatcher, $model->category_id), $model);
    }

    public function update(Request $request, string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findEntry($dispatcher, $entry);

        $dispatcher->dispatch(UpdateFaqEntry::class, $model, FaqEntryInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Question saved.')]);

        return to_route('admin.faq.entries.edit', $model->id);
    }

    public function destroy(string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findEntry($dispatcher, $entry);
        $categoryId = $model->category_id;

        $dispatcher->dispatch(DeleteFaqEntry::class, $model);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Question deleted.')]);

        return to_route('admin.faq.categories.edit', $categoryId);
    }

    public function publish(string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->setPublished($entry, $dispatcher, true);
    }

    public function unpublish(string $entry, ActionDispatcher $dispatcher): RedirectResponse
    {
        return $this->setPublished($entry, $dispatcher, false);
    }

    public function reorder(Request $request, string $category, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->findCategory($dispatcher, $category);

        $data = $request->validate(['ids' => ['present', 'array'], 'ids.*' => ['ulid']]);

        $dispatcher->dispatch(ReorderFaqEntries::class, $model, array_values($data['ids']));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Order saved.')]);

        return back();
    }

    private function setPublished(string $entry, ActionDispatcher $dispatcher, bool $published): RedirectResponse
    {
        $model = $this->findEntry($dispatcher, $entry);

        $dispatcher->dispatch(UpdateFaqEntry::class, $model, FaqEntryInput::ofEntry($model, published: $published));

        Inertia::flash('toast', ['type' => 'success', 'message' => $published ? __('Question published.') : __('Question unpublished.')]);

        return back();
    }

    private function page(Request $request, ActionDispatcher $dispatcher, FaqCategory $category, ?FaqEntry $entry): Response
    {
        $categories = $dispatcher->query(FaqCategoriesQuery::class, app(ConsoleScope::class)->brandIds())
            ->where('brand_id', $category->brand_id)
            ->orderBy('position')->orderBy('id')
            ->get(['id', 'title']);

        return Inertia::render('admin/faq/EntryEdit', [
            'brand' => ['id' => $category->brand_id, 'name' => app(ConsoleScope::class)->brandNames()[$category->brand_id] ?? '—'],
            'category' => ['id' => $category->id, 'title' => $category->title],
            'entry' => $entry === null ? null : FaqEntryEditData::ofModel($entry)->toArray(),
            'categories' => $categories->map(static fn (FaqCategory $row): array => ['id' => $row->id, 'title' => $row->title])->all(),
            'canUploadImages' => $this->holds($request, PlatformPermission::ManageMedia),
        ]);
    }
}
