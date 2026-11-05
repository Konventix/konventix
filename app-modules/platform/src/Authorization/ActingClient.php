<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * The software a person acts through, for the audit trail (D-MCP-04): when an
 * AI client calls the MCP server, the actor stays the person — their
 * capabilities, their name in every record — and this names the OAuth client
 * beside them. Bound `scoped` so an Octane worker never carries one request's
 * client into the next. Compliance's `AuditRecorder` adds it to the context
 * of every entry written while it is set.
 */
final class ActingClient
{
    private ?string $kind = null;

    private ?string $id = null;

    public function set(string $kind, string $id): void
    {
        $this->kind = $kind;
        $this->id = $id;
    }

    /**
     * @return array{via: string, via_id: string}|null
     */
    public function context(): ?array
    {
        return $this->kind === null || $this->id === null ? null : ['via' => $this->kind, 'via_id' => $this->id];
    }
}
