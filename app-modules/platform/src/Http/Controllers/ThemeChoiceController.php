<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\ChooseTheme;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\ThemeChoiceInput;

/**
 * `/settings/appearance`'s theme choice (D-THM-07), saved for the brand of
 * the host it is sent to. Answers a redirect back: the new
 * `themeSelection` arrives with the next page, and `brandTheme.ts` swaps
 * the stylesheet without a reload.
 */
final class ThemeChoiceController
{
    public function __invoke(Request $request, ThemeChoiceInput $data, ChooseTheme $chooseTheme, BrandContext $brands): RedirectResponse
    {
        $brand = $brands->current();

        abort_if($brand === null || $request->user() === null, 404);

        $chooseTheme->handle($brand, (string) $request->user()->getAuthIdentifier(), $data->themeId);

        return back();
    }
}
