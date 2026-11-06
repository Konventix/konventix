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

    /** @var array<string, string> route name => why it has no tool */
    private array $exemptions = [];

    /**
     * Says why a `/v1` endpoint has no tool (#735): an API-only route (a file
     * upload, money, a document too large for an answer). The owning module
     * declares it next to its tools in `registerMcpTools()`, so parallel work
     * on different modules never edits one shared list. `McpToolCoverageTest`
     * fails for a `/v1` route that is neither a tool nor exempted here, and
     * for an exemption without a reason or whose route is gone or has a tool.
     */
    public function exempt(string $route, string $reason): void
    {
        if (trim($reason) === '') {
            throw new LogicException("The MCP exemption for [{$route}] needs a reason.");
        }

        $this->exemptions[$route] = $reason;
    }

    /**
     * @return array<string, string> route name => reason, sorted
     */
    public function exemptions(): array
    {
        $exemptions = $this->exemptions;
        ksort($exemptions, SORT_STRING);

        return $exemptions;
    }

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
