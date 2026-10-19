<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Data\DeskInboxData;
use Konventix\Competition\Desk\DeskInbox;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Queries\DeskInboxCompetitionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The desk's chat inbox (spec A7.2, D-CHT-11): every room of one
 * competition, the page and its JSON refetch (pings and the 15-second poll).
 * Open to the desk and to community moderators (`DeskPowers`, asked first —
 * 403 otherwise); the competition is read through
 * `DeskInboxCompetitionsQuery`, which needs no Competition capability
 * because a moderator holds none (ADR-0015 step 4, R25, R26). A brand
 * without Community has no chat: the console's "module not enabled" answer.
 * Nothing here calls Community.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class DeskInboxController
{
    use ScopesToOperator;

    public function show(Request $request, string $competition, DeskInbox $inbox, ActionDispatcher $dispatcher): Response
    {
        $data = $this->inbox($request, $competition, $inbox, $dispatcher);

        // The props carry previews of private team chat: keep them out of
        // the browser's readable history after logout, like the desk page.
        Inertia::encryptHistory();

        return Inertia::render('admin/competitions/desk/Chat', [
            'inbox' => $data,
        ]);
    }

    public function data(Request $request, string $competition, DeskInbox $inbox, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json($this->inbox($request, $competition, $inbox, $dispatcher));
    }

    private function inbox(Request $request, string $competition, DeskInbox $inbox, ActionDispatcher $dispatcher): DeskInboxData
    {
        $powers = $this->deskPowers($request);
        abort_unless($powers->opensChatInbox(), 403);

        /** @var Competition $model */
        $model = $dispatcher->query(DeskInboxCompetitionsQuery::class, app(ConsoleScope::class)->brandIds())->whereKey($competition)->firstOrFail();

        $this->ensureOperatorOwns($model->brand_id);

        throw_unless(
            app(ModuleGate::class)->isActiveForBrand('community', $model->brand_id),
            new ModuleInactiveInConsole('community'),
        );

        return $inbox->for($model, (string) ($request->user() ?? abort(401))->getAuthIdentifier(), $powers);
    }
}
