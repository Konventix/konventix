<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\AddAdminFavorite;
use Konventix\Platform\Actions\RemoveAdminFavorite;
use Konventix\Platform\Actions\ReorderAdminFavorites;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\AdminFavoriteData;
use Konventix\Platform\Data\AdminFavoriteOrderData;
use Konventix\Platform\Models\AdminFavorite;
use Konventix\Platform\Queries\MyAdminFavoritesQuery;

/**
 * Operator console: per-user pinned admin shortcuts (ADR-0029), ported
 * concept from LanCore's NavFavorites + SidebarFavoriteController. Route
 * middleware already requires the admin host, auth and
 * platform.access-admin; favorites are the person's own rows (step-5 R52), since
 * pinning is a personal preference, not a capability.
 */
class AdminFavoriteController
{
    public function store(AdminFavoriteData $data, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(AddAdminFavorite::class, $request->user(), $data);

        return back();
    }

    /**
     * Persist a drag-reorder of the sidebar favorites (ADR-0042). Ids the user
     * does not own are dropped rather than fatal — a second tab may have
     * unpinned one since this list was rendered.
     */
    public function reorder(AdminFavoriteOrderData $data, Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(ReorderAdminFavorites::class, $request->user(), $data->ids);

        return back();
    }

    public function destroy(Request $request, AdminFavorite $favorite, ActionDispatcher $dispatcher): RedirectResponse
    {
        // Another person's favourite does not exist for this one (404).
        $own = $dispatcher->query(MyAdminFavoritesQuery::class)->whereKey($favorite->getKey())->firstOrFail();

        $dispatcher->dispatch(RemoveAdminFavorite::class, $request->user(), $own);

        return back();
    }
}
