<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions;

use BackedEnum;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Events\McpGrantsRevokedForAll;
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
 * The operator ends every connection of every person to every AI client
 * (ADR-0096, review item L3). The MCP switch does not do this: switched off,
 * tokens stay stored and work again when it is switched back on. Clients are
 * not blocked, so people can connect again; each approves again.
 */
final class RevokeAllMcpGrants implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageMcpClients;
    }

    /** Only the operator whose console this is. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $scope = app(ConsoleScope::class);

        return $actor->type === ActorType::System || ($scope->isResolved() && $scope->operatorId() === $arguments[0]);
    }

    public function handle(string $operatorId): int
    {
        $actor = app(ActorContext::class)->current();
        $grants = app(GrantRevoker::class)->revokeAllForOperator($operatorId);

        app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'revoked'], max(1, $grants));
        AfterCommit::dispatch(new McpGrantsRevokedForAll($actor?->type === ActorType::User ? $actor->id : null, $grants));

        return $grants;
    }
}
