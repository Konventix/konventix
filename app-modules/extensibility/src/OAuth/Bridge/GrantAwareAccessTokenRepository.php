<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth\Bridge;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\OAuth\GrantContext;
use Laravel\Passport\Bridge\AccessTokenRepository;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;

/**
 * Stamps every access token with when its grant began: now for a fresh
 * authorization code, the replaced token's stamp for a refresh (carried by
 * `GrantContext`). That is what the absolute grant lifetime counts from.
 */
final class GrantAwareAccessTokenRepository extends AccessTokenRepository
{
    public function __construct(Dispatcher $events, private readonly GrantContext $context)
    {
        parent::__construct($events);
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        parent::persistNewAccessToken($accessTokenEntity);

        DB::table('oauth_access_tokens')
            ->where('id', $accessTokenEntity->getIdentifier())
            ->update(['grant_started_at' => $this->context->startedAt ?? now()]);
    }
}
