<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Operator;

/**
 * Caddy's on-demand TLS probe (`/caddy/ask`): is this host one of ours — an
 * operator's console host or a brand's domain? Dispatched as
 * `platform:caddy-ask` (step-5 R53); `[0]` is the lower-cased host.
 *
 * @implements Query<Operator>
 */
final class KnownHostsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $host = (string) ($arguments[0] ?? '');

        return Operator::query()
            ->where('admin_host', $host)
            // #383: the token API host needs a certificate too (on-demand TLS installations).
            ->orWhere('api_host', $host)
            // D-MCP-06: the MCP host needs a certificate too. Deliberately NOT gated on `mcp_enabled` (L7): a certificate
            // issued before the operator flips the switch means the switch takes effect at once, and a disabled host
            // only ever answers 403 `mcp_disabled` (EnsureMcpEnabled), so there is nothing to protect by withholding it.
            ->orWhere('mcp_host', $host)
            ->orWhereHas('brands', fn (Builder $brands) => $brands->whereHas('domains', fn (Builder $domains) => $domains->where('host', $host)));
    }
}
