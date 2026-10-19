<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * Checks an ID token the way OIDC Core §3.1.3.7 asks (#534, spec §3): the
 * signature against the provider's JWKS (one refetch when it fails — key
 * rotation), then `iss`, `aud` (and `azp` with several audiences), `exp`,
 * `iat` and the `nonce` this sign-in sent. Asymmetric algorithms only (R12).
 *
 * `JWT::$leeway` is a static of the library: it is set for the one decode
 * and put back, so a long-running worker never keeps another value.
 */
final class IdTokenVerifier
{
    /** @var list<string> */
    public const array ALGORITHMS = ['RS256', 'RS384', 'RS512', 'PS256', 'PS384', 'PS512', 'ES256', 'ES384', 'EdDSA'];

    private const int LEEWAY_SECONDS = 60;

    private const int REFETCH_SECONDS = 60;

    public function __construct(private readonly OidcDiscovery $discovery) {}

    /**
     * @return array<string, mixed> the token's claims
     *
     * @throws OidcSignInFailed
     */
    public function verify(string $idToken, OidcProviderMetadata $metadata, string $clientId, string $nonce): array
    {
        if ($nonce === '') {
            throw new InvalidArgumentException('The expected nonce must not be empty.');
        }

        $claims = $this->decode($idToken, $metadata);

        if (($claims['iss'] ?? null) !== $metadata->issuer) {
            throw new OidcSignInFailed('issuer');
        }

        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];

        if (! in_array($clientId, $audiences, true)) {
            throw new OidcSignInFailed('audience');
        }

        if ((count($audiences) > 1 || array_key_exists('azp', $claims)) && ($claims['azp'] ?? null) !== $clientId) {
            throw new OidcSignInFailed('authorized_party');
        }

        if (! is_numeric($claims['exp'] ?? null) || ! is_numeric($claims['iat'] ?? null)) {
            throw new OidcSignInFailed('timestamps');
        }

        $tokenNonce = $claims['nonce'] ?? null;

        if (! is_string($tokenNonce) || ! hash_equals($nonce, $tokenNonce)) {
            throw new OidcSignInFailed('nonce');
        }

        return $claims;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws OidcSignInFailed
     */
    private function decode(string $jwt, OidcProviderMetadata $metadata): array
    {
        $keys = $this->discovery->keys($metadata);

        try {
            return $this->decodeWith($jwt, $keys);
        } catch (OidcSignInFailed $failure) {
            throw $failure;
        } catch (ExpiredException|BeforeValidException) {
            throw new OidcSignInFailed('expired');
        } catch (SignatureInvalidException $failure) {
            return $this->refetchOrFail($jwt, $metadata, $keys, knownKey: true);
        } catch (UnexpectedValueException) {
            return $this->refetchOrFail($jwt, $metadata, $keys, knownKey: false);
        } catch (Throwable) {
            throw new OidcSignInFailed('token');
        }
    }

    /**
     * Key rotation buys one look at a fresh key set: only for a token naming a
     * `kid` the cached set lacks, or failing against the key of its own `kid`
     * — never for a malformed token — and at most once a minute whatever the
     * tokens say, so forged tokens cannot make the provider's JWKS endpoint a
     * target.
     *
     * @param  array<string, Key>  $keys
     * @return array<string, mixed>
     *
     * @throws OidcSignInFailed
     */
    private function refetchOrFail(string $jwt, OidcProviderMetadata $metadata, array $keys, bool $knownKey): array
    {
        $kid = $this->keyId($jwt);

        $worthIt = $kid !== null && (! isset($keys[$kid]) || $knownKey);

        if (! $worthIt || ! Cache::add('identity:console-oidc:jwks-refetch:'.sha1($metadata->jwksUri), 1, self::REFETCH_SECONDS)) {
            throw new OidcSignInFailed('signature');
        }

        try {
            return $this->decodeWith($jwt, $this->discovery->keys($metadata, fresh: true));
        } catch (OidcSignInFailed $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new OidcSignInFailed('signature');
        }
    }

    private function keyId(string $jwt): ?string
    {
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $jwt)[0]), true);
        $kid = is_array($header) ? ($header['kid'] ?? null) : null;

        return is_string($kid) && $kid !== '' ? $kid : null;
    }

    /**
     * @param  array<string, Key>  $keys
     * @return array<string, mixed>
     */
    private function decodeWith(string $jwt, array $keys): array
    {
        // The library fills the header only into an object it is handed.
        $headers = new stdClass;
        $previous = JWT::$leeway;
        JWT::$leeway = self::LEEWAY_SECONDS;

        try {
            $payload = JWT::decode($jwt, $keys, $headers);
        } finally {
            JWT::$leeway = $previous;
        }

        if (! in_array($headers->alg ?? null, self::ALGORITHMS, true)) {
            throw new OidcSignInFailed('algorithm');
        }

        /** @var array<string, mixed> */
        return json_decode((string) json_encode($payload), true, 512, JSON_THROW_ON_ERROR);
    }
}
