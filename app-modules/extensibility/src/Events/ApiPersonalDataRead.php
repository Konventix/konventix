<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A token read a list or record of personal data through `/v1` (#735, the
 * token API's counterpart of `McpPersonalDataRead`; production runs the API
 * with MCP switched off). Records who (the token, and the person who issued
 * it), when, which endpoint and how many records; never the data, the
 * arguments or the answer.
 */
final readonly class ApiPersonalDataRead implements AuditableEvent
{
    public function __construct(
        public string $tokenId,
        public ?string $issuerUserId,
        public string $route,
        public ?string $brandId,
        public int $count,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.api.personal-data-read',
            brandId: $this->brandId,
            context: ['route' => $this->route, 'count' => $this->count],
            actorType: 'api_token',
            actorId: $this->tokenId,
            onBehalfOfUserId: $this->issuerUserId,
        );
    }
}
