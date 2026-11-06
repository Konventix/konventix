<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Extensibility\Actions\RevokeMcpGrant;
use Konventix\Extensibility\Data\ConnectedAppData;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\Queries\MyMcpGrantsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * "Connected applications" in the person's own console: the AI clients they
 * approved, and the button that ends each one now (D-MCP "Verbundene Apps").
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class ConnectedAppsController
{
    public function index(ActionDispatcher $dispatcher): Response
    {
        $clients = $dispatcher->query(MyMcpGrantsQuery::class)->get();

        return Inertia::render('admin/connected-apps/Index', [
            'apps' => ConnectedAppData::ofModels($clients),
        ]);
    }

    public function destroy(McpClient $client, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(RevokeMcpGrant::class, $client);

        return to_route('admin.connected-apps.index');
    }
}
