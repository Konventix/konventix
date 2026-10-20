<?php

declare(strict_types=1);

namespace Konventix\Messaging\Events;

/**
 * A bounce for one of our deliveries was collected and recorded (SPEC.md
 * "Public contract", #562 D19). Dispatched after commit, once per recorded
 * bounce (a re-read duplicate announces nothing). `bounceType` is `hard` or
 * `soft`. Payload is scalars/ULIDs only (ADR-0004).
 */
final class MessageBounced
{
    public function __construct(
        public readonly string $messageId,
        public readonly string $brandId,
        public readonly ?string $recipientId,
        public readonly string $bounceType,
        public readonly ?string $statusCode,
        public readonly string $bouncedAt,
    ) {}
}
