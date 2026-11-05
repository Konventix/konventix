<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Enums\Permission;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * Every OAuth client of the operator that anyone ever consented to (argument
 * `[0]`: the operator ULID), with how many people hold a grant that is not revoked and not older than the refresh lifetime and when it
 * was last used. Registrations nobody consented to are not listed — they hold
 * nothing and are pruned (`mcp:prune`). Also the console page's capability check.
 *
 * @implements Query<McpClient>
 */
final class McpClientsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageMcpClients;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $consented = DB::table('oauth_access_tokens')->select('client_id');

        return McpClient::query()
            ->where('operator_id', (string) ($arguments[0] ?? ''))
            ->whereIn('id', $consented)
            ->addSelect([
                'people' => DB::table('oauth_access_tokens')->selectRaw('count(distinct user_id)')->whereColumn('client_id', 'oauth_clients.id')->where('revoked', false)->where('expires_at', '>', now()->subDays((int) config('extensibility.mcp.refresh_token_days'))),
                'last_used_at' => DB::table('oauth_access_tokens')->selectRaw('max(last_used_at)')->whereColumn('client_id', 'oauth_clients.id'),
            ])
            ->orderBy('revoked')
            ->orderBy('name');
    }
}
