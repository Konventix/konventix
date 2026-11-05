<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

/** The operator switched the MCP server on or off (D-MCP-06). Compliance audits it. */
final readonly class OperatorMcpSwitched
{
    public function __construct(
        public string $operatorId,
        public bool $enabled,
        public ?string $actorUserId,
    ) {}
}
