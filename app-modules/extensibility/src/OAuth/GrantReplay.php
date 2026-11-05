<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Events\McpGrantRevoked;
use Konventix\Extensibility\Models\McpClient;
use Konventix\Platform\Observability\Metrics;

/**
 * What happens when a credential that must be used once is used again (OAuth
 * 2.1 §4.3.1 for codes, §4.3.3 / RFC 9700 §4.14.2 for rotated refresh tokens,
 * review item 2): nobody can tell the client from a thief, so the whole grant
 * — every token, refresh token and open code the person gave that client —
 * ends, and the person approves again. Tokens that are already dead are not
 * "replayed": a client retrying after the person disconnected it changes
 * nothing and records nothing.
 */
final class GrantReplay
{
    public function __construct(private readonly GrantRevoker $revoker) {}

    /**
     * @param  string  $reason  `refresh_replay`, `code_replay` or `grant_expired`; kept in the audit entry
     */
    public function endGrant(?string $userId, ?string $clientId, string $reason): void
    {
        if ($userId === null || $clientId === null) {
            return;
        }

        $live = DB::table('oauth_access_tokens')->where('user_id', $userId)->where('client_id', $clientId)->where('revoked', false)->exists()
            || DB::table('oauth_auth_codes')->where('user_id', $userId)->where('client_id', $clientId)->where('revoked', false)->exists();

        if (! $live) {
            return;
        }

        $this->revoker->revokeForUserAndClient($userId, $clientId);
        app(Metrics::class)->increment('extensibility_mcp_oauth_total', ['event' => $reason]);

        event(new McpGrantRevoked($userId, $clientId, (string) McpClient::query()->whereKey($clientId)->value('name'), $reason));
    }
}
