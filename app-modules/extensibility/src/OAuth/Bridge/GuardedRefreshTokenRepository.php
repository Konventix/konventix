<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth\Bridge;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\OAuth\GrantContext;
use Konventix\Extensibility\OAuth\GrantReplay;
use Laravel\Passport\Bridge\RefreshTokenRepository;

/**
 * Passport's refresh-token repository with three additions (review item 2):
 *
 * - the row is read `FOR UPDATE`, inside the transaction `TokenController`
 *   opens around the grant, so two requests redeeming one refresh token run
 *   one after the other: the second finds the token already rotated;
 * - a rotated (revoked) token presented again is a replay: the whole grant
 *   ends (`GrantReplay`);
 * - a grant older than `extensibility.mcp.grant_lifetime_days` is not
 *   refreshed, however recently it was: the person approves again. The grant's
 *   start is handed to the access token that replaces this one.
 */
final class GuardedRefreshTokenRepository extends RefreshTokenRepository
{
    public function __construct(Dispatcher $events, private readonly GrantReplay $replay, private readonly GrantContext $context)
    {
        parent::__construct($events);
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        $refresh = DB::table('oauth_refresh_tokens')->where('id', $tokenId)->lockForUpdate()->first();

        if ($refresh === null) {
            return true;
        }

        $access = DB::table('oauth_access_tokens')->where('id', $refresh->access_token_id)->first();

        if ((bool) $refresh->revoked) {
            $this->replay->endGrant($access?->user_id, $access?->client_id, 'refresh_replay');

            return true;
        }

        if ($access === null) {
            return true;
        }

        $started = Carbon::parse($access->grant_started_at ?? $access->created_at);

        if ($started->lt(now()->subDays((int) config('extensibility.mcp.grant_lifetime_days')))) {
            $this->replay->endGrant($access->user_id, $access->client_id, 'grant_expired');

            return true;
        }

        $this->context->startedAt = $started;

        return false;
    }
}
