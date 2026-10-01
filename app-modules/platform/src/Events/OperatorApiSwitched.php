<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

/** The operator switched the token API on or off (ADR-0073 point 5). Compliance audits it. */
final readonly class OperatorApiSwitched
{
    public function __construct(
        public string $operatorId,
        public bool $enabled,
        public ?string $actorUserId,
    ) {}
}
