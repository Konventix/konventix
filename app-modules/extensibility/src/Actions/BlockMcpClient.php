<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions;

use BackedEnum;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Events\McpClientBlocked;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\OAuth\GrantRevoker;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The operator blocks an OAuth client (D-MCP "die Konsole zeigt dem Operator
 * alle Clients und erlaubt Sperren"): the client may no longer authorize or
 * refresh, and every grant anyone made to it ends at once, so the very next
 * call of every connected person with that client fails. Blocking cannot be
 * undone — the client registers again and each person consents again.
 */
final class BlockMcpClient implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageMcpClients;
    }

    /** The client belongs to the operator whose console this is. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        /** @var McpClient $client */
        $client = $arguments[0];
        $scope = app(ConsoleScope::class);

        return $actor->type === ActorType::System || ! $scope->isResolved() || $scope->operatorId() === $client->operator_id;
    }

    public function handle(McpClient $client): void
    {
        $actor = app(ActorContext::class)->current();
        $userId = $actor?->type === ActorType::User ? $actor->id : null;

        app(GrantRevoker::class)->blockClient($client, $userId);
        app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'revoked']);

        AfterCommit::dispatch(new McpClientBlocked((string) $client->getKey(), $client->name, $userId));
    }
}
