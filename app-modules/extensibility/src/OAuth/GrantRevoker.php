<?php

declare(strict_types=1);

namespace Konventix\Extensibility\OAuth;

use Defuse\Crypto\Crypto;
use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Models\McpClient;
use Laravel\Passport\Passport;
use Throwable;

/**
 * Every way a grant ends (ADR-0096, D-MCP-02 "Der Widerruf wirkt sofort"):
 * the person revokes a client in their account, the operator blocks one, a
 * client revokes its own token, an account is merged or erased. All of them
 * set `revoked` on the access token, its refresh tokens and any unredeemed
 * authorization codes. The resource side reads `revoked` from the database on
 * every call, so the next call fails — there is no cache to wait out.
 */
final class GrantRevoker
{
    /** One access token and the refresh tokens that mint new ones from it. */
    public function revokeToken(string $accessTokenId): void
    {
        DB::transaction(function () use ($accessTokenId): void {
            DB::table('oauth_access_tokens')->where('id', $accessTokenId)->update(['revoked' => true]);
            DB::table('oauth_refresh_tokens')->where('access_token_id', $accessTokenId)->update(['revoked' => true]);
        });
    }

    /** A person's grant to one client: all tokens and open codes of that pair. */
    public function revokeForUserAndClient(string $userId, string $clientId): void
    {
        DB::transaction(function () use ($userId, $clientId): void {
            $ids = DB::table('oauth_access_tokens')->where('user_id', $userId)->where('client_id', $clientId)->pluck('id');

            DB::table('oauth_access_tokens')->whereIn('id', $ids)->update(['revoked' => true]);
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->update(['revoked' => true]);
            DB::table('oauth_auth_codes')->where('user_id', $userId)->where('client_id', $clientId)->update(['revoked' => true]);
        });
    }

    /** Everything a person granted, to every client. */
    public function revokeForUser(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            $ids = DB::table('oauth_access_tokens')->where('user_id', $userId)->pluck('id');

            DB::table('oauth_access_tokens')->whereIn('id', $ids)->update(['revoked' => true]);
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->update(['revoked' => true]);
            DB::table('oauth_auth_codes')->where('user_id', $userId)->update(['revoked' => true]);
        });
    }

    /**
     * Every grant anyone made to any client of one operator (review item L3).
     * The clients stay usable: people approve again. Returns how many grants
     * (person and client pairs) were live.
     */
    public function revokeAllForOperator(string $operatorId): int
    {
        return DB::transaction(function () use ($operatorId): int {
            $clients = DB::table('oauth_clients')->where('operator_id', $operatorId)->pluck('id');
            $grants = DB::table('oauth_access_tokens')->whereIn('client_id', $clients)->where('revoked', false)->distinct()->count(DB::raw("user_id || ':' || client_id"));
            $ids = DB::table('oauth_access_tokens')->whereIn('client_id', $clients)->pluck('id');

            DB::table('oauth_access_tokens')->whereIn('id', $ids)->update(['revoked' => true]);
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->update(['revoked' => true]);
            DB::table('oauth_auth_codes')->whereIn('client_id', $clients)->update(['revoked' => true]);

            return $grants;
        });
    }

    /** The operator blocks a client: the client itself, and every grant made to it. */
    public function blockClient(McpClient $client, ?string $byUserId): void
    {
        DB::transaction(function () use ($client, $byUserId): void {
            $client->forceFill(['revoked' => true, 'revoked_at' => now(), 'revoked_by_user_id' => $byUserId])->save();

            $ids = DB::table('oauth_access_tokens')->where('client_id', $client->getKey())->pluck('id');

            DB::table('oauth_access_tokens')->whereIn('id', $ids)->update(['revoked' => true]);
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->update(['revoked' => true]);
            DB::table('oauth_auth_codes')->where('client_id', $client->getKey())->update(['revoked' => true]);
        });
    }

    /**
     * RFC 7009 for a public client: the presented value is the access token
     * (a JWT) or the refresh token (an encrypted payload). Revoked only when
     * it names this client. True when something was revoked.
     */
    public function revokeByPresentedToken(string $presented, McpClient $client): bool
    {
        $accessTokenId = $this->accessTokenIdOf($presented, (string) $client->getKey());

        if ($accessTokenId === null) {
            return false;
        }

        $this->revokeToken($accessTokenId);

        return true;
    }

    private function accessTokenIdOf(string $presented, string $clientId): ?string
    {
        if (strlen($presented) > 4096) {
            return null;
        }

        // A refresh token: league's encrypted JSON payload (signed by the application key's authenticated encryption).
        try {
            $payload = json_decode(Crypto::decryptWithPassword($presented, Passport::tokenEncryptionKey(app('encrypter'))), true);

            if (is_array($payload) && ($payload['client_id'] ?? null) === $clientId && is_string($payload['access_token_id'] ?? null)) {
                return $payload['access_token_id'];
            }
        } catch (Throwable) {
            // not a refresh token; try an access token
        }

        // An access token: the JWT id names the row; the row must belong to this client.
        $parts = explode('.', $presented);

        if (count($parts) !== 3) {
            return null;
        }

        $claims = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        $id = is_array($claims) ? ($claims['jti'] ?? null) : null;

        if (! is_string($id) || DB::table('oauth_access_tokens')->where('id', $id)->where('client_id', $clientId)->doesntExist()) {
            return null;
        }

        return $id;
    }
}
