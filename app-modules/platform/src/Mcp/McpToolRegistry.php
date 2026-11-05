<?php

declare(strict_types=1);

namespace Konventix\Platform\Mcp;

use LogicException;

/**
 * The tools every module registered for the MCP server (D-MCP-05), filled by
 * `ModuleServiceProvider::registerMcpTools()` at boot. A singleton that
 * outlives a request under Octane: it holds specifications only, never
 * request state. Extensibility reads it; no module reads another's entries.
 */
final class McpToolRegistry
{
    /** @var array<string, McpToolSpec> */
    private array $tools = [];

    public function register(McpToolSpec ...$specs): void
    {
        foreach ($specs as $spec) {
            if (isset($this->tools[$spec->name])) {
                throw new LogicException("MCP tool [{$spec->name}] is registered twice.");
            }

            foreach ($this->tools as $other) {
                if ($other->route === $spec->route) {
                    throw new LogicException("Route [{$spec->route}] already has the MCP tool [{$other->name}].");
                }
            }

            $this->tools[$spec->name] = $spec;
        }
    }

    /**
     * @return array<string, McpToolSpec> by name, sorted
     */
    public function all(): array
    {
        $tools = $this->tools;
        ksort($tools, SORT_STRING);

        return $tools;
    }

    public function find(string $name): ?McpToolSpec
    {
        return $this->tools[$name] ?? null;
    }
}
