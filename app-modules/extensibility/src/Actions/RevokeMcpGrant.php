<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Actions;

use BackedEnum;
use Konventix\Extensibility\Events\McpGrantRevoked;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Extensibility\OAuth\GrantRevoker;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Observability\Metrics;
use Konventix\Platform\Operators\OperatorContext;

/**
 * A person disconnects an application from their own account (D-MCP "Verbundene
 * Apps"): every token, refresh token and open code they gave that client ends
 * now. Only the person's own grant — the actor is always the subject — and
 * only a client of this operator.
 */
final class RevokeMcpGrant implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        /** @var McpClient $client */
        $client = $arguments[0];

        return $actor->type === ActorType::User
            && $client->operator_id === (string) app(OperatorContext::class)->current()?->getKey();
    }

    public function handle(McpClient $client): void
    {
        $userId = (string) app(ActorContext::class)->current()?->id;

        app(GrantRevoker::class)->revokeForUserAndClient($userId, (string) $client->getKey());
        app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => 'revoked']);

        AfterCommit::dispatch(new McpGrantRevoked($userId, (string) $client->getKey(), $client->name));
    }
}
