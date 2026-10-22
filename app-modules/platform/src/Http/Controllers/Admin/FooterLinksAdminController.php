<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\UpdateFooterColumns;
use Konventix\Platform\Actions\UpdateFooterLinks;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Blocks\BlockEditorContexts;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Data\Blocks\BlockTypeOptionData;
use Konventix\Platform\Data\FooterColumnData;
use Konventix\Platform\Data\FooterColumnsData;
use Konventix\Platform\Data\FooterLinkData;
use Konventix\Platform\Data\FooterLinksData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\FooterColumnsQuery;
use Konventix\Platform\Queries\FooterLinksQuery;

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
    public function edit(Request $request, OperatorContext $context, ConsoleSelection $selection, BlockRegistry $registry, BlockEditorContexts $contexts, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $links = $dispatcher->query(FooterLinksQuery::class);
        $columns = $dispatcher->query(FooterColumnsQuery::class);
        abort_if($context->current() === null, 404);

        // The console scope's brands (#163): the operator's own, and only
        // the held ones for a brand user.
        $brands = $scope->brands();

        // The brand whose own list is edited beside the operator-wide one:
        // picked on this page, else the console's selection — the same
        // default-not-scope the roles page uses. No pick means the brand
        // forms stay hidden, never that the page dead-ends.
        $brandId = $request->string('brand')->toString() ?: $selection->brandId();
        $brand = $brandId === null ? null : $brands->firstWhere('id', $brandId);

        // Every footer block type is Platform's own, so no brand needs to be
        // in context to answer whether they're active.
        $types = array_intersect_key($registry->editable(), array_flip(UpdateFooterColumns::FOOTER_BLOCKS));

        return Inertia::render('admin/settings/FooterLinks', [
            'brands' => $brands->map(fn (Brand $candidate): array => [
                'id' => $candidate->getKey(),
                'name' => $candidate->name,
            ])->all(),
            // Only an operator user may replace the operator-wide footer; a
            // brand user's save of it would be a 403, so the forms stay out (#370).
            'canEditOperatorWide' => $scope->allBrandsAllowed(),
            'operatorLinks' => $this->linksOf(clone $links, null),
            'brand' => $brand === null ? null : ['id' => $brand->getKey(), 'name' => $brand->name],
            'brandLinks' => $brand === null ? null : $this->linksOf(clone $links, $brand->getKey()),
            'operatorColumns' => $this->columnsOf(clone $columns, null),
            'brandColumns' => $brand === null ? null : $this->columnsOf(clone $columns, $brand->getKey()),
            'types' => array_values(array_map(
                fn ($type): array => BlockTypeOptionData::ofType($type)->toArray(),
                $types,
            )),
            // Each composer's editor context: the shared keys and the offered
            // types' own options (D-PLT-15), for the operator-wide columns
            // and for the picked brand's.
            'operatorColumnsContext' => $contexts->forFooterColumns(null, $types)->toArray(),
            'brandColumnsContext' => $brand === null ? null : $contexts->forFooterColumns($brand, $types)->toArray(),
        ]);
    }

    /**
     * @param  Builder<FooterLink>  $links
     * @return array<int, FooterLinkData>
     */
    private function linksOf(Builder $links, ?string $brandId): array
    {
        return $links
            ->when($brandId === null, fn ($query) => $query->whereNull('brand_id'))
            ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
            ->inDisplayOrder()
            ->get()
            ->map(fn (FooterLink $link): FooterLinkData => FooterLinkData::ofModel($link))
            ->all();
    }

    /**
     * @param  Builder<FooterColumn>  $columns
     * @return array<int, FooterColumnData>
     */
    private function columnsOf(Builder $columns, ?string $brandId): array
    {
        return $columns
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
    ): RedirectResponse {
        // The operator's own footer (brandId null) is written by operator
        // users only: the Action's row rule answers 403 (step-5 R64).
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
    ): RedirectResponse {
        // The operator's own footer (brandId null) is written by operator
        // users only: the Action's row rule answers 403 (step-5 R64).
        $dispatcher->dispatch(UpdateFooterColumns::class, $context->current() ?? abort(404), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Footer columns saved.')]);

        // Keep the picked brand, or the brand's own forms would vanish on
        // the very save that filled them.
        return to_route('admin.settings.footer.edit', array_filter(['brand' => $data->brandId]));
    }
}
