<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

/**
 * What the provider's discovery document says about it (#534) — the parts
 * this client uses. `ofDocument()` refuses a document without the four
 * endpoints a sign-in needs.
 */
final readonly class OidcProviderMetadata
{
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public ?string $userinfoEndpoint,
        public string $jwksUri,
        /** True when the provider accepts the client secret only in the form body (R12). */
        public bool $clientSecretPost,
    ) {}

    /**
     * @param  array<string, mixed>  $document
     *
     * @throws OidcUnavailable when a required endpoint is missing
     */
    public static function ofDocument(array $document): self
    {
        $required = [];

        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $key) {
            $value = $document[$key] ?? null;

            if (! is_string($value) || trim($value) === '') {
                throw new OidcUnavailable('discovery_invalid');
            }

            $required[$key] = trim($value);

            if ($key !== 'issuer' && ! self::isSecureUrl($required[$key])) {
                throw new OidcUnavailable('discovery_invalid');
            }
        }

        $userinfo = $document['userinfo_endpoint'] ?? null;
        if (is_string($userinfo) && trim($userinfo) !== '' && ! self::isSecureUrl(trim($userinfo))) {
            throw new OidcUnavailable('discovery_invalid');
        }

        $methods = $document['token_endpoint_auth_methods_supported'] ?? null;
        $methods = is_array($methods) ? $methods : ['client_secret_basic'];

        return new self(
            issuer: $required['issuer'],
            authorizationEndpoint: $required['authorization_endpoint'],
            tokenEndpoint: $required['token_endpoint'],
            userinfoEndpoint: is_string($userinfo) && trim($userinfo) !== '' ? trim($userinfo) : null,
            jwksUri: $required['jwks_uri'],
            clientSecretPost: ! in_array('client_secret_basic', $methods, true) && in_array('client_secret_post', $methods, true),
        );
    }

    /**
     * Tokens, codes and the client secret travel to these URLs: https only,
     * `http` solely in the `local` environment (a developer's own provider).
     */
    public static function isSecureUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return false;
        }

        return $scheme === 'https' || ($scheme === 'http' && app()->environment('local'));
    }
}
