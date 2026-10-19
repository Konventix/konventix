<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\ConsoleSso\OidcProviderMetadata;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * "Verbindung testen" (#534 spec §6.3): what discovery and the key set said,
 * or why they could not be read. No sign-in happens.
 */
#[TypeScript]
final class ConsoleOidcConnectionTestData extends Data
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $issuer,
        public readonly ?string $authorizationEndpoint,
        public readonly ?string $tokenEndpoint,
        public readonly ?string $userinfoEndpoint,
        public readonly int $keyCount,
        public readonly ?string $error,
    ) {}

    public static function succeeded(OidcProviderMetadata $metadata, int $keyCount): self
    {
        return new self(
            ok: true,
            issuer: $metadata->issuer,
            authorizationEndpoint: $metadata->authorizationEndpoint,
            tokenEndpoint: $metadata->tokenEndpoint,
            userinfoEndpoint: $metadata->userinfoEndpoint,
            keyCount: $keyCount,
            error: null,
        );
    }

    public static function failed(string $error): self
    {
        return new self(false, null, null, null, null, 0, $error);
    }
}
