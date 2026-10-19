<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Firebase\JWT\JWK;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The provider's discovery document and key set (#534, spec §3), each cached
 * for an hour. `keys(fresh: true)` is the one refetch a failed signature
 * buys (key rotation, `IdTokenVerifier`). The cache holds the plain arrays
 * the provider sent, never objects (config.md, the unserialize allowlist).
 *
 * `reachable()` is the login page's question; it remembers a failure for a
 * minute so a dead provider does not cost every page view a timeout.
 *
 * Stateless — nothing about a request or the settings is captured, so it is
 * safe under Octane.
 */
final class OidcDiscovery
{
    public const int TTL_SECONDS = 3600;

    private const int DOWN_SECONDS = 60;

    private const int CONNECT_TIMEOUT_SECONDS = 5;

    private const int TIMEOUT_SECONDS = 10;

    /**
     * @throws OidcUnavailable
     */
    public function metadata(string $issuer, bool $fresh = false): OidcProviderMetadata
    {
        if (! OidcProviderMetadata::isSecureUrl($issuer)) {
            throw new OidcUnavailable('discovery_invalid');
        }

        $key = 'identity:console-oidc:discovery:'.sha1($issuer);
        $cached = $fresh ? null : Cache::get($key);

        if (is_array($cached)) {
            /** @var array<string, mixed> $cached */
            return OidcProviderMetadata::ofDocument($cached);
        }

        $document = $this->fetchJson(rtrim($issuer, '/').'/.well-known/openid-configuration');
        $metadata = OidcProviderMetadata::ofDocument($document);

        // OIDC Discovery §4.3: the document names the issuer it was fetched
        // for, compared exactly: the settings store the form the operator
        // entered, and tokens carry the provider's own spelling.
        if ($metadata->issuer !== $issuer) {
            throw new OidcUnavailable('discovery_issuer_mismatch');
        }

        Cache::put($key, $document, self::TTL_SECONDS);
        Cache::forget($this->downKey($issuer));

        return $metadata;
    }

    /**
     * The verification keys by key id. A key without `alg` is read as RS256
     * (R12) whatever its type; for an EC or OKP key without `alg` that makes
     * the key unusable rather than loose, since a token's algorithm must
     * match the key's.
     *
     * @return array<string, Key>
     *
     * @throws OidcUnavailable
     */
    public function keys(OidcProviderMetadata $metadata, bool $fresh = false): array
    {
        $key = 'identity:console-oidc:jwks:'.sha1($metadata->jwksUri);
        $cached = $fresh ? null : Cache::get($key);

        if (is_array($cached)) {
            /** @var array<string, mixed> $cached */
            return $this->parseKeySet($cached);
        }

        $jwks = $this->fetchJson($metadata->jwksUri);
        $keys = $this->parseKeySet($jwks);

        // C15: only a key set that parsed is remembered; a broken answer
        // must not block sign-ins for the whole TTL.
        Cache::put($key, $jwks, self::TTL_SECONDS);

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $jwks
     * @return array<string, Key>
     *
     * @throws OidcUnavailable
     */
    private function parseKeySet(array $jwks): array
    {
        try {
            // R12: a key without `alg` is RS256, the OIDC default.
            $keys = JWK::parseKeySet($jwks, 'RS256');
        } catch (Throwable) {
            throw new OidcUnavailable('jwks_invalid');
        }

        if ($keys === []) {
            throw new OidcUnavailable('jwks_invalid');
        }

        return $keys;
    }

    public function reachable(string $issuer): bool
    {
        if (Cache::has($this->downKey($issuer))) {
            return false;
        }

        try {
            $this->metadata($issuer);

            return true;
        } catch (OidcUnavailable) {
            Cache::put($this->downKey($issuer), true, self::DOWN_SECONDS);

            return false;
        }
    }

    /**
     * The settings page's connection test: discovery and key set, both
     * fetched fresh, no sign-in.
     *
     * @return array{metadata: OidcProviderMetadata, keyCount: int}
     *
     * @throws OidcUnavailable
     */
    public function probe(string $issuer): array
    {
        $metadata = $this->metadata($issuer, fresh: true);

        return ['metadata' => $metadata, 'keyCount' => count($this->keys($metadata, fresh: true))];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws OidcUnavailable
     */
    private function fetchJson(string $url): array
    {
        try {
            $response = Http::acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                // An answer that is not the document is a failure; a redirect
                // would also leave the https-only rule behind.
                ->withoutRedirecting()
                ->get($url);
        } catch (ConnectionException) {
            throw new OidcUnavailable('unreachable');
        }

        $json = $response->successful() ? $response->json() : null;

        if (! is_array($json)) {
            throw new OidcUnavailable('bad_response');
        }

        /** @var array<string, mixed> $json */
        return $json;
    }

    private function downKey(string $issuer): string
    {
        return 'identity:console-oidc:down:'.sha1($issuer);
    }
}
