<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers\Admin\Concerns;

use BackedEnum;
use Illuminate\Http\Request;
use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Providers\FaqServiceProvider;
use Konventix\Faq\Queries\FaqCategoriesQuery;
use Konventix\Faq\Queries\FaqEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Keeps FAQ's console to the brands this console user may see that run FAQ
 * (ADR-0029, #163, #420). Every row is found through a Query narrowed to the
 * console scope — the capability is checked first, by the Query, so a person
 * without it is told 403 before any 404 — and the row's brand is then held to
 * the module gate here. A row outside the scope answers 404, never 403 (no
 * existence leak); a visible brand with FAQ off answers the console's "module
 * not enabled" page.
 */
trait ScopesToOperator
{
    /**
     * The page's capability, asked before the request body or the module is
     * looked at. The empty brand list reads nothing; the call *is* the check.
     */
    private function requireManageEntries(ActionDispatcher $dispatcher): void
    {
        $dispatcher->query(FaqCategoriesQuery::class, []);
    }

    private function findCategory(ActionDispatcher $dispatcher, string $category): FaqCategory
    {
        /** @var FaqCategory|null $model */
        $model = $dispatcher->query(FaqCategoriesQuery::class, app(ConsoleScope::class)->brandIds())->find($category);

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function findEntry(ActionDispatcher $dispatcher, string $entry): FaqEntry
    {
        /** @var FaqEntry|null $model */
        $model = $dispatcher->query(FaqEntriesQuery::class, app(ConsoleScope::class)->brandIds())->find($entry);

        abort_if($model === null, 404);

        $this->ensureOperatorOwns($model->brand_id);

        return $model;
    }

    private function ensureOperatorOwns(string $brandId): void
    {
        if (in_array($brandId, $this->operatorBrandIds(), true)) {
            return;
        }

        // A brand this console user may see, with the module off: say so
        // (#420). Any other brand stays a plain 404 — no existence leak.
        throw_if(app(ConsoleScope::class)->allows($brandId), new ModuleInactiveInConsole(FaqServiceProvider::moduleName()));

        abort(404);
    }

    /**
     * The brands this console user may see that have `faq` on, asked per
     * brand through `isActiveForBrand()`, which never touches the ambient
     * brand. Asked afresh on every call and never kept on `$this`: a
     * controller can outlive its request under Octane.
     *
     * @return list<string>
     */
    private function operatorBrandIds(): array
    {
        $gate = app(ModuleGate::class);

        return array_values(array_filter(
            app(ConsoleScope::class)->brandIds(),
            static fn (string $brandId): bool => $gate->isActiveForBrand(FaqServiceProvider::moduleName(), $brandId),
        ));
    }

    /**
     * A page's affordance for a capability the module does not own (managing
     * media): asked of the `Actor`, never the Gate.
     */
    private function holds(Request $request, BackedEnum $capability): bool
    {
        $user = $request->user();

        return $user !== null && Actor::fromPrincipal($user)->can($capability);
    }
}
