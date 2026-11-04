<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

/**
 * What a tool call came to: the text for the client, and whether it is an
 * error (`isError`, MCP's tool-level failure, as opposed to a protocol error).
 */
final readonly class ToolOutcome
{
    public function __construct(public bool $isError, public string $text, public string $status = 'ok', public ?string $brandId = null, public bool $dryRun = false) {}
}
