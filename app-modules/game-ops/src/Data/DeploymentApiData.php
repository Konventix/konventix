<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\Deployment;
use Spatie\LaravelData\Data;

/**
 * One server a session used, as the token API tells it (#751). A manual
 * server's passwords are write-only: the row says whether each is set, never
 * what it is. The deployment's `failure_detail` is left out as well: it holds
 * the provider's own words, which an integration neither needs nor gets.
 */
final class DeploymentApiData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly int $attempt,
        public readonly string $provider,
        public readonly string $state,
        public readonly ?string $leaseId,
        public readonly ?string $endpoint,
        public readonly ?string $allocatedAt,
        public readonly ?string $expiresAt,
        public readonly ?string $releasedAt,
        public readonly bool $rconPasswordSet,
        public readonly bool $serverPasswordSet,
    ) {}

    public static function ofModel(Deployment $deployment): self
    {
        $secrets = $deployment->manual_secrets ?? [];

        return new self(
            id: (string) $deployment->getKey(),
            attempt: (int) $deployment->attempt,
            provider: $deployment->provider->value,
            state: $deployment->state->value,
            leaseId: $deployment->lease_id,
            endpoint: ($deployment->host !== null && $deployment->port !== null) ? $deployment->host.':'.$deployment->port : null,
            allocatedAt: $deployment->allocated_at?->toIso8601String(),
            expiresAt: $deployment->expires_at?->toIso8601String(),
            releasedAt: $deployment->released_at?->toIso8601String(),
            rconPasswordSet: trim((string) ($secrets['rcon_password'] ?? '')) !== '',
            serverPasswordSet: trim((string) ($secrets['server_password'] ?? '')) !== '',
        );
    }
}
