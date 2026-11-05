<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Both halves of the authorization-code flow with PKCE (#534, spec §3): the
 * URL that sends the browser to the provider, and — when it comes back with
 * a code — the token request, the ID-token check and, when the groups claim
 * is missing there, the userinfo completion. Reads client id, secret,
 * scopes and the groups claim from `ConsoleOidcSettings` on every call.
 */
final class OidcClient
{
    private const int CONNECT_TIMEOUT_SECONDS = 5;

    private const int TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly ConsoleOidcSettings $settings,
        private readonly IdTokenVerifier $verifier,
    ) {}

    /** RFC 7636 S256: base64url(sha256(verifier)) without padding. */
    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public function authorizationUrl(OidcProviderMetadata $metadata, string $redirectUri, string $state, string $nonce, string $verifier, bool $reauthenticate = false): string
    {
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => (string) $this->settings->clientId(),
            'redirect_uri' => $redirectUri,
            'scope' => implode(' ', $this->settings->scopes()),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::codeChallenge($verifier),
            'code_challenge_method' => 'S256',
            // OIDC Core §3.1.2.1: make the provider ask for credentials again even with a live single-sign-on session.
            ...($reauthenticate ? ['prompt' => 'login', 'max_age' => 0] : []),
        ], '', '&', PHP_QUERY_RFC3986);

        $separator = str_contains($metadata->authorizationEndpoint, '?') ? '&' : '?';

        return $metadata->authorizationEndpoint.$separator.$query;
    }

    /**
     * @throws OidcSignInFailed
     */
    public function identityFromCallback(OidcProviderMetadata $metadata, string $code, string $redirectUri, string $verifier, string $nonce): OidcIdentity
    {
        $tokens = $this->exchange($metadata, $code, $redirectUri, $verifier);
        $claims = $this->verifier->verify($tokens['id_token'], $metadata, (string) $this->settings->clientId(), $nonce);
        $groupsClaim = $this->settings->groupsClaim();

        // Spec §3: claims come from the ID token, completed from userinfo
        // when the groups claim is absent there. The ID token wins on every
        // claim both carry; userinfo about another subject is refused
        // (OIDC Core §5.3.2).
        if (! array_key_exists($groupsClaim, $claims) && $metadata->userinfoEndpoint !== null && $tokens['access_token'] !== null) {
            $userinfo = $this->userinfo($metadata->userinfoEndpoint, $tokens['access_token']);

            if (($userinfo['sub'] ?? null) !== ($claims['sub'] ?? null)) {
                throw new OidcSignInFailed('userinfo_subject');
            }

            // One source for the address and its verification: userinfo
            // speaks for them only when the ID token carries neither.
            if (array_key_exists('email', $claims) || array_key_exists('email_verified', $claims)) {
                unset($userinfo['email'], $userinfo['email_verified']);
            }

            $claims += $userinfo;
        }

        return OidcIdentity::ofClaims($claims, $groupsClaim);
    }

    /**
     * @return array{id_token: string, access_token: string|null}
     *
     * @throws OidcSignInFailed
     */
    private function exchange(OidcProviderMetadata $metadata, string $code, string $redirectUri, string $verifier): array
    {
        $clientId = (string) $this->settings->clientId();
        $secret = (string) $this->settings->clientSecret();
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $verifier,
        ];

        $request = Http::asForm()->acceptJson()
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::TIMEOUT_SECONDS)
            ->withoutRedirecting();

        if ($metadata->clientSecretPost) {
            $form['client_id'] = $clientId;
            $form['client_secret'] = $secret;
        } else {
            // RFC 6749 §2.3.1: both parts form-urlencoded before Basic.
            $request = $request->withBasicAuth(urlencode($clientId), urlencode($secret));
        }

        try {
            $response = $request->post($metadata->tokenEndpoint, $form);
        } catch (ConnectionException) {
            throw new OidcUnavailable('unreachable');
        }

        $json = $response->json();

        if (! $response->successful() || ! is_array($json) || ! is_string($json['id_token'] ?? null)) {
            throw new OidcSignInFailed('token_exchange');
        }

        return [
            'id_token' => $json['id_token'],
            'access_token' => is_string($json['access_token'] ?? null) ? $json['access_token'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws OidcSignInFailed
     */
    private function userinfo(string $endpoint, string $accessToken): array
    {
        try {
            $response = Http::acceptJson()->withToken($accessToken)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withoutRedirecting()
                ->get($endpoint);
        } catch (ConnectionException) {
            throw new OidcUnavailable('unreachable');
        }

        $json = $response->json();

        if (! $response->successful() || ! is_array($json)) {
            throw new OidcSignInFailed('userinfo');
        }

        /** @var array<string, mixed> $json */
        return $json;
    }
}
