<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Resources\Actions\SetRowGroupName;
use Konventix\Resources\Data\RowGroupNameData;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Queries\SeatClaimsAdminQuery;

/**
 * An organiser edits or clears the group name of a row ticket (ADR-0090,
 * D-RES-14) — at any time, also after the event has started, which is how an
 * unfit name leaves the public plan. The claim is found through the console's
 * query (404 outside the scope, 403 without `view-resources`); the write is
 * `SetRowGroupName` in operator mode (`resources.book-on-behalf`, ADR-0015).
 */
final class RowGroupNameAdminController
{
    public function update(Request $request, string $claim, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        /** @var ResourceClaim $model */
        $model = $dispatcher->query(SeatClaimsAdminQuery::class, $scope->brandIds())->findOrFail($claim);
        $data = RowGroupNameData::validateAndCreate($request);

        $dispatcher->dispatch(
            SetRowGroupName::class,
            $model,
            $data->groupName,
            SetRowGroupName::ACTOR_OPERATOR,
            (string) $request->user()->getKey(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The group name is saved.')]);

        return back();
    }
}
