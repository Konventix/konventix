<?php

declare(strict_types=1);

namespace Konventix\Faq\Http\Controllers;

use Illuminate\Http\RedirectResponse;

/**
 * Old links land on the help page. Eventula's only public help URL was `/help`
 * (its entries were `id="{nice_name}"` anchors on that one page, which the
 * importer keeps as slugs), so the shapes redirected here are the ones the
 * rollout checklist names: `/faq` and `/help/{category}`. The category slug is
 * used as the anchor, which the page also gives to each category.
 */
final class LegacyHelpRedirectController
{
    public function __invoke(?string $categorySlug = null): RedirectResponse
    {
        return redirect('/help'.($categorySlug === null ? '' : '#'.$categorySlug), 301);
    }
}
