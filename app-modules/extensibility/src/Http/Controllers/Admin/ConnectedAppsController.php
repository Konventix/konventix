<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Extensibility\Actions\RevokeMcpGrant;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\OAuth\RedirectUriPolicy;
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
            'apps' => $clients->map(fn (McpClient $client): array => [
                'id' => (string) $client->getKey(),
                'name' => $client->name,
                'redirectHost' => RedirectUriPolicy::host($client->redirect_uris[0] ?? ''),
                'connectedAt' => $this->instant($client->getAttribute('connected_at')),
                'lastUsedAt' => $this->instant($client->getAttribute('last_used_at')),
            ])->all(),
        ]);
    }

    public function destroy(McpClient $client, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(RevokeMcpGrant::class, $client);

        return to_route('admin.connected-apps.index');
    }

    private function instant(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->utc()->toIso8601String();
    }
}
