<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Data\DeskInboxData;
use Konventix\Competition\Desk\DeskInbox;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Modules\ModuleInactiveInConsole;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The desk's chat inbox (spec A7.2, D-CHT-11): every room of one
 * competition, the page and its JSON refetch (pings and the 15-second poll).
 * Open to `competition.record-results` or `community.moderate-community`
 * (Community's capability, by name). A brand without Community has no
 * chat: the console's "module not enabled" answer. The room panel talks to
 * Community's own console routes (`admin.rooms.*`) from the browser;
 * nothing here calls Community.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class DeskInboxController
{
    use ScopesToOperator;

    private const string MODERATE_COMMUNITY = 'community.moderate-community';

    public function show(Request $request, string $competition, DeskInbox $inbox): Response
    {
        $data = $this->inbox($request, $competition, $inbox);

        // The props carry previews of private team chat: keep them out of
        // the browser's readable history after logout, like the desk page.
        Inertia::encryptHistory();

        return Inertia::render('admin/competitions/desk/Chat', [
            'inbox' => $data,
        ]);
    }

    public function data(Request $request, string $competition, DeskInbox $inbox): JsonResponse
    {
        return response()->json($this->inbox($request, $competition, $inbox));
    }

    private function inbox(Request $request, string $competition, DeskInbox $inbox): DeskInboxData
    {
        abort_unless(Gate::any([Permission::RecordResults->value, self::MODERATE_COMMUNITY]), 403);

        /** @var Competition $model */
        $model = Competition::withoutBrandScope()->findOrFail($competition);

        $this->ensureOperatorOwns($model->brand_id);

        throw_unless(
            app(ModuleGate::class)->isActiveForBrand('community', $model->brand_id),
            new ModuleInactiveInConsole('community'),
        );

        return $inbox->for($model, (string) ($request->user() ?? abort(401))->getAuthIdentifier());
    }
}
