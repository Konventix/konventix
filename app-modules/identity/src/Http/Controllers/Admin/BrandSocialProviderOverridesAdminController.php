<?php

declare(strict_types=1);

namespace Konventix\Identity\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Konventix\Identity\Actions\SaveBrandSocialProviderOverrides;
use Konventix\Identity\Data\SaveBrandSocialProviderOverridesData;
use Konventix\Identity\Queries\SocialProviderSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;

/**
 * Operator console: a brand's sign-in switches (#533), saved from the card on
 * the brand edit page (`IdentityServiceProvider::registerBrandSettingsCards()`).
 *
 * Dispatcher-only (ADR-0015). Order: the Data object is validated while
 * the controller's arguments resolve, then the Query is asked so a missing
 * capability answers 403 before the brand guard can say 404, then the
 * Action, whose dispatch 404s a brand outside the console scope before it
 * checks the capability and the console scope again. `{brand}` binds
 * Platform's Brand, which is not brand-scoped.
 */
final class BrandSocialProviderOverridesAdminController
{
    public function update(Brand $brand, SaveBrandSocialProviderOverridesData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->query(SocialProviderSettingsQuery::class);

        $dispatcher->dispatch(SaveBrandSocialProviderOverrides::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sign-in settings for this brand saved.')]);

        return back();
    }
}
