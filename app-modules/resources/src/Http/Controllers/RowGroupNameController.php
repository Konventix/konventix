<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Resources\Actions\SetRowGroupName;
use Konventix\Resources\Data\RowGroupNameData;
use Konventix\Resources\Queries\MySeatClaimQuery;

/**
 * The buyer names, renames or clears the group of their row ticket's row
 * (ADR-0090, D-RES-14), from "Meine Registrierung". Ownership is the whole
 * authorisation, for the reason `SeatPickController` says: `MySeatClaimQuery`
 * (R12) has no row for anybody else, so `firstOrFail()` answers 404 and a
 * stranger learns nothing. The limit, the refused characters and the "until the
 * event starts" rule are `SetRowGroupName`'s. Translates HTTP to Data and the
 * dispatcher and nothing more.
 */
final class RowGroupNameController
{
    public function update(Request $request, string $registration, ActionDispatcher $dispatcher): RedirectResponse
    {
        $claim = $dispatcher->query(MySeatClaimQuery::class, $registration)->firstOrFail();
        $data = RowGroupNameData::validateAndCreate($request);

        $dispatcher->dispatch(
            SetRowGroupName::class,
            $claim,
            $data->groupName,
            SetRowGroupName::ACTOR_REGISTRANT,
            (string) $request->user()->getAuthIdentifier(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The group name is saved.')]);

        return back();
    }
}
