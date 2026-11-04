<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The applications the signed-in person has connected (their own grants only):
 * clients of this operator with at least one live grant of theirs, each with
 * when it was first connected and last used. A grant is live while its access
 * token is unexpired or its refresh token can still mint one, and not revoked.
 *
 * @implements Query<McpClient>
 */
final class MyMcpGrantsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $user = $actor->id;
        $live = DB::table('oauth_access_tokens as t')
            ->where('t.user_id', $user)
            ->where('t.revoked', false)
            ->where(fn ($q) => $q->where('t.expires_at', '>', now())->orWhereExists(fn ($r) => $r->select(DB::raw(1))->from('oauth_refresh_tokens as r')->whereColumn('r.access_token_id', 't.id')->where('r.revoked', false)->where('r.expires_at', '>', now())));

        return McpClient::query()
            ->where('operator_id', (string) app(OperatorContext::class)->current()?->getKey())
            ->where('revoked', false)
            ->whereIn('id', (clone $live)->select('t.client_id'))
            ->addSelect([
                'connected_at' => DB::table('oauth_access_tokens')->selectRaw('min(created_at)')->whereColumn('client_id', 'oauth_clients.id')->where('user_id', $user),
                'last_used_at' => DB::table('oauth_access_tokens')->selectRaw('max(last_used_at)')->whereColumn('client_id', 'oauth_clients.id')->where('user_id', $user),
            ])
            ->orderBy('name');
    }
}
