<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Admission\Actions\SaveBrandBadgeRules;
use Konventix\Admission\Actions\SetBrandBadgePdf;
use Konventix\Admission\Data\BrandBadgeRulesData;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Media\MediaUploadRules;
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

    /**
     * The brand's A6 badge PDF (#759, D-BDG-14): a two-page A6 file. Checked
     * by the Action; a bad file answers 422 with the reason.
     */
    public function pdf(Request $request, Brand $brand, ActionDispatcher $dispatcher): RedirectResponse
    {
        $validated = $request->validate(['file' => ['required', 'file', 'mimes:pdf', 'max:'.MediaUploadRules::MAX_KILOBYTES]]);

        $dispatcher->dispatch(SetBrandBadgePdf::class, $brand, $validated['file'], (string) $request->user()?->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Badge PDF saved.')]);

        return back();
    }

    public function removePdf(Request $request, Brand $brand, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(SetBrandBadgePdf::class, $brand, null, (string) $request->user()?->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Badge PDF removed.')]);

        return back();
    }
}
