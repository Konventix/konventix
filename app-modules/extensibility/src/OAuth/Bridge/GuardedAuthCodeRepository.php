<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth\Bridge;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\OAuth\GrantReplay;
use Laravel\Passport\Bridge\AuthCodeRepository;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;

/**
 * Passport's authorization-code repository with two additions:
 *
 * - `extensibility.mcp.auth_code_minutes` is real (Passport hardcodes ten
 *   minutes in the grant, review item L2). The library checks only the expiry
 *   it put INTO the code (ten minutes), so the shorter one is set on the row
 *   here and enforced on redemption below; it can only shorten the ten;
 * - a code redeemed a second time ends the grant it created (item 2), and the
 *   row is read `FOR UPDATE` so two simultaneous redemptions cannot both pass.
 */
final class GuardedAuthCodeRepository extends AuthCodeRepository
{
    public function __construct(private readonly GrantReplay $replay) {}

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $limit = now()->addMinutes(max(1, (int) config('extensibility.mcp.auth_code_minutes')))->toDateTimeImmutable();

        if ($authCodeEntity->getExpiryDateTime() > $limit) {
            $authCodeEntity->setExpiryDateTime($limit);
        }

        parent::persistNewAuthCode($authCodeEntity);
    }

    public function isAuthCodeRevoked(string $codeId): bool
    {
        $code = DB::table('oauth_auth_codes')->where('id', $codeId)->lockForUpdate()->first();

        if ($code === null) {
            return true;
        }

        if ((bool) $code->revoked) {
            $this->replay->endGrant($code->user_id, $code->client_id, 'code_replay');

            return true;
        }

        // Expired by the row's own, shorter lifetime: refused like a revoked code, but nobody replayed anything.
        return $code->expires_at !== null && Carbon::parse($code->expires_at)->isPast();
    }
}
