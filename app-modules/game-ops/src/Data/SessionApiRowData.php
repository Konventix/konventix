<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Carbon\CarbonImmutable;
use Konventix\GameOps\Models\MatchSession;
use Spatie\LaravelData\Data;

/**
 * One row of the token API's session list (#751): the console's row
 * (`SessionRowData`) with the event's id in place of its name, which GameOps
 * does not know. Reads the extra columns `SessionsQuery` selects. The endpoint
 * is host and port, never a password.
 */
final class SessionApiRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $eventId,
        public readonly string $label,
        public readonly string $gameLabel,
        public readonly string $scheduledAt,
        public readonly string $state,
        public readonly bool $unhealthy,
        public readonly ?string $failureReason,
        public readonly ?string $provider,
        public readonly ?string $endpoint,
        public readonly ?string $expiresAt,
    ) {}

    public static function ofRow(MatchSession $session): self
    {
        $host = $session->getAttribute('deployment_host');
        $port = $session->getAttribute('deployment_port');
        $expires = $session->getAttribute('deployment_expires_at');

        return new self(
            id: (string) $session->getKey(),
            brandId: (string) $session->brand_id,
            eventId: (string) $session->event_id,
            label: SessionRowData::labelOf($session),
            gameLabel: SessionRowData::gameLabelOf($session),
            scheduledAt: $session->scheduled_at->toIso8601String(),
            state: $session->state->value,
            unhealthy: $session->unhealthy_since !== null,
            failureReason: $session->failure_reason?->value,
            provider: $session->getAttribute('deployment_provider'),
            endpoint: ($host !== null && $port !== null) ? $host.':'.$port : null,
            expiresAt: $expires === null ? null : CarbonImmutable::parse((string) $expires)->toIso8601String(),
        );
    }
}
