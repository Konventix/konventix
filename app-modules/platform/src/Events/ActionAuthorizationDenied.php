<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

/**
 * A refused state change (ADR-0015 "Denials"): security-relevant and bounded
 * in volume. A plain kernel event — Compliance subscribes and writes it to
 * the audit trail, because Platform must not depend on a module.
 */
final readonly class ActionAuthorizationDenied
{
    public function __construct(
        public string $actionClass,
        public string $capability,
        public string $actorType,
        public string $actorId,
        public ?string $subjectId,
        public ?string $brandId,
    ) {}
}
