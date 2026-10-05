<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Models\GameOpsConnection;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One connection card (design §11 "Connections"): the configuration in
 * clear, every write-only secret as "set or not" — whether, never what.
 */
#[TypeScript]
final class ConnectionCardData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly ConnectionKind $kind,
        public readonly bool $configured,
        public readonly ?string $baseUrl,
        public readonly ?string $tokenUrl,
        public readonly ?string $clientId,
        public readonly ?string $username,
        public readonly ?string $webhookBaseUrl,
        public readonly bool $passwordSet,
        public readonly bool $webhookHmacSet,
        public readonly bool $tokenSet,
        public readonly ?string $lastTestedAt,
        public readonly ?string $lastTestOutcome,
    ) {}

    public static function ofConnection(string $brandId, string $brandName, ConnectionKind $kind, ?GameOpsConnection $connection): self
    {
        return new self(
            brandId: $brandId,
            brandName: $brandName,
            kind: $kind,
            configured: $connection !== null,
            baseUrl: $connection?->base_url,
            tokenUrl: $connection?->secret('token_url'),
            clientId: $connection?->secret('client_id'),
            username: $connection?->secret('username'),
            webhookBaseUrl: $connection?->secret('webhook_base_url'),
            passwordSet: $connection?->hasSecret('password') ?? false,
            webhookHmacSet: $connection?->hasSecret('webhook_hmac') ?? false,
            tokenSet: $connection?->hasSecret('token') ?? false,
            lastTestedAt: $connection?->last_tested_at?->toIso8601String(),
            lastTestOutcome: $connection?->last_test_outcome,
        );
    }
}
