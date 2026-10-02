<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\UpdateFooterColumns;
use Konventix\Platform\Actions\UpdateFooterLinks;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Data\Blocks\BlockTypeOptionData;
use Konventix\Platform\Data\FooterColumnData;
use Konventix\Platform\Data\FooterColumnsData;
use Konventix\Platform\Data\FooterLinkData;
use Konventix\Platform\Data\FooterLinksData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the footer every brand-facing page renders (ADR-0029).
 * Route middleware already requires the admin host, auth and
 * `platform.access-admin`; the capability is checked here.
 *
 * No `{operator}` parameter, for the same reason the operator settings page
 * has none: the admin host resolves exactly one operator, and a parameter
 * would invent a way to edit somebody else's footer.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class FooterLinksAdminController
{
    public function edit(Request $request, OperatorContext $context, ConsoleSelection $selection, BlockRegistry $registry, ConsoleScope $scope): Response
    {
        Gate::authorize(Permission::ManageFooterLinks->value);

        $operator = $context->current() ?? abort(404);

        // The console scope's brands (#163): the operator's own, and only
        // the held ones for a brand user.
        $brands = $scope->brands();

        // The brand whose own list is edited beside the operator-wide one:
        // picked on this page, else the console's selection — the same
        // default-not-scope the roles page uses. No pick means the brand
        // forms stay hidden, never that the page dead-ends.
        $brandId = $request->string('brand')->toString() ?: $selection->brandId();
        $brand = $brandId === null ? null : $brands->firstWhere('id', $brandId);

        return Inertia::render('admin/settings/FooterLinks', [
            'brands' => $brands->map(fn (Brand $candidate): array => [
                'id' => $candidate->getKey(),
                'name' => $candidate->name,
            ])->all(),
            // Only an operator user may replace the operator-wide footer; a
            // brand user's save of it would be a 403, so the forms stay out (#370).
            'canEditOperatorWide' => $scope->allBrandsAllowed(),
            'operatorLinks' => $this->linksOf($operator, null),
            'brand' => $brand === null ? null : ['id' => $brand->getKey(), 'name' => $brand->name],
            'brandLinks' => $brand === null ? null : $this->linksOf($operator, $brand->getKey()),
            'operatorColumns' => $this->columnsOf($operator, null),
            'brandColumns' => $brand === null ? null : $this->columnsOf($operator, $brand->getKey()),
            // Both footer block types are Platform's own, so no brand needs
            // to be in context to answer whether they're active.
            'types' => array_values(array_map(
                fn ($type): array => BlockTypeOptionData::ofType($type)->toArray(),
                array_intersect_key($registry->editable(), array_flip(['text', 'social-links'])),
            )),
        ]);
    }

    /**
     * @return array<int, FooterLinkData>
     */
    private function linksOf(Operator $operator, ?string $brandId): array
    {
        return FooterLink::query()
            ->where('operator_id', $operator->getKey())
            ->when($brandId === null, fn ($query) => $query->whereNull('brand_id'))
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->inDisplayOrder()
            ->get()
            ->map(fn (FooterLink $link): FooterLinkData => FooterLinkData::ofModel($link))
            ->all();
    }

    /**
     * @return array<int, FooterColumnData>
     */
    private function columnsOf(Operator $operator, ?string $brandId): array
    {
        return FooterColumn::query()
            ->where('operator_id', $operator->getKey())
            ->when($brandId === null, fn ($query) => $query->whereNull('brand_id'))
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->orderBy('position')
            ->get()
            // `items()`, not `toArray()`: the constructor takes actual
            // BlockData instances (StaticPageData::ofModel does the same),
            // and DataCollectionOf's cast only applies through `::from()`.
            ->map(fn (FooterColumn $column): FooterColumnData => new FooterColumnData($column->heading, $column->blocks?->items() ?? []))
            ->all();
    }

    public function update(
        FooterLinksData $data,
        ActionDispatcher $dispatcher,
        OperatorContext $context,
        ConsoleScope $scope,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageFooterLinks->value);
        $this->ensureOperatorWideAllowed($data->brandId, $scope);

        $dispatcher->dispatch(UpdateFooterLinks::class, $context->current() ?? abort(404), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Footer saved.')]);

        // Keep the picked brand, or the brand's own forms would vanish on
        // the very save that filled them.
        return to_route('admin.settings.footer.edit', array_filter(['brand' => $data->brandId]));
    }

    public function updateColumns(
        FooterColumnsData $data,
        ActionDispatcher $dispatcher,
        OperatorContext $context,
        ConsoleScope $scope,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageFooterLinks->value);
        $this->ensureOperatorWideAllowed($data->brandId, $scope);

        $dispatcher->dispatch(UpdateFooterColumns::class, $context->current() ?? abort(404), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Footer columns saved.')]);

        // Keep the picked brand, or the brand's own forms would vanish on
        // the very save that filled them.
        return to_route('admin.settings.footer.edit', array_filter(['brand' => $data->brandId]));
    }

    /**
     * No brand means the operator-wide footer every brand renders: only an
     * operator user may replace it (#163). The brand's own id is already
     * held to the console scope by the data class's `VisibleBrand` rule.
     */
    private function ensureOperatorWideAllowed(?string $brandId, ConsoleScope $scope): void
    {
        abort_unless($brandId !== null || $scope->allBrandsAllowed(), 403);
    }
}
