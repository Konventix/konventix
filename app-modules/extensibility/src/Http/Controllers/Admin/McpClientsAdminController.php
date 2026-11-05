<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Extensibility\Actions\BlockMcpClient;
use Konventix\Extensibility\Actions\RevokeAllMcpGrants;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\OAuth\RedirectUriPolicy;
use Konventix\Extensibility\Queries\McpClientsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The operator's view of every OAuth client that was ever approved on the MCP
 * server, with the one lever that matters: block (D-MCP).
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class McpClientsAdminController
{
    public function index(ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $clients = $dispatcher->query(McpClientsQuery::class, (string) $scope->operatorId())->get();

        return Inertia::render('admin/mcp-clients/Index', [
            'clients' => $clients->map(fn (McpClient $client): array => [
                'id' => (string) $client->getKey(),
                'name' => $client->name,
                'redirectHost' => RedirectUriPolicy::host($client->redirect_uris[0] ?? ''),
                'people' => (int) $client->getAttribute('people'),
                'blocked' => $client->revoked,
                'lastUsedAt' => ($used = $client->getAttribute('last_used_at')) === null ? null : Carbon::parse($used)->utc()->toIso8601String(),
            ])->all(),
        ]);
    }

    /** Ends every connection of every person to every client; the clients stay, people approve again. */
    public function revokeAll(ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $grants = (int) $dispatcher->dispatch(RevokeAllMcpGrants::class, (string) $scope->operatorId());

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} No connection was active.|{1} :count connection ended.|[2,*] :count connections ended.', $grants, ['count' => $grants])]);

        return back();
    }

    public function block(McpClient $client, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(BlockMcpClient::class, $client);

        return to_route('admin.mcp-clients.index');
    }
}
