<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Models\Deployment;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One server a session used (spec §4.5). `manual_secrets` is deliberately
 * not here: the RCON and server passwords never reach the browser.
 */
#[TypeScript]
final class DeploymentRowData extends Data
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
        public readonly ?string $failureDetail,
    ) {}

    public static function ofModel(Deployment $deployment): self
    {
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
            failureDetail: $deployment->failure_detail,
        );
    }
}
