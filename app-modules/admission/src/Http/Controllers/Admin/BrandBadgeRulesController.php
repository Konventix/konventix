<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Konventix\Admission\Actions\SaveBrandBadgeRules;
use Konventix\Admission\Data\BrandBadgeRulesData;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The brand's badge rules, saved from the card on the brand page (#759). The
 * Data object is validated first; the dispatcher answers 404 outside the
 * console scope and 403 without `platform.manage-brands` (ADR-0015).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class BrandBadgeRulesController
{
    public function update(Brand $brand, BrandBadgeRulesData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(SaveBrandBadgeRules::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Badge rules saved.')]);

        return back();
    }
}
