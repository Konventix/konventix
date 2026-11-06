<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Mcp;

use Konventix\Platform\Mcp\McpToolRegistry;
use Laravel\Mcp\Server;

/**
 * The Konventix MCP server (ADR-0096): tools only — no prompts, resources,
 * sampling or subscriptions (out of scope). The tools are whatever the modules
 * registered with Platform's `McpToolRegistry`; this class adds none.
 * `laravel/mcp` speaks the protocol (Streamable HTTP, JSON-RPC, tool listing
 * and calls); authentication, host, scope and every authorization decision
 * are Konventix's own and run before and inside the tool, never in the package.
 */
final class McpServer extends Server
{
    protected string $name = 'Konventix';

    protected string $version = '1.0.0';

    protected string $instructions = <<<'TEXT'
        Konventix is an event management platform. These tools read and change an operator's data with exactly the rights of the person who connected this client; a call the person may not make fails with a `forbidden` error and changes nothing.
        Start with list_brands: most tools take the brand slug as `brand`. Writing tools accept `dryRun: true` where offered, to preview a change, and `idempotencyKey` so a repeated call acts once. Lists are paged: pass `nextCursor` back as `cursor`.
        TEXT;

    /** @var array<string, array<string, bool>> */
    protected array $capabilities = [
        self::CAPABILITY_TOOLS => ['listChanged' => false],
    ];

    /** One page holds every tool: clients do not all follow `nextCursor` on tools/list. */
    public int $maxPaginationLength = 400;

    public int $defaultPaginationLength = 400;

    protected function boot(): void
    {
        // The list shows each person the tools they may use (#667); a call is not filtered, see ListVisibleTools.
        $this->addMethod('tools/list', ListVisibleTools::class);

        $tools = [];

        foreach (app(McpToolRegistry::class)->all() as $spec) {
            // Two tools are the person's own view of an endpoint that was written for a token (see their classes).
            $tools[] = match ($spec->name) {
                'list_brands' => new ListBrandsTool($spec, app(EndpointCaller::class)),
                'whoami' => new WhoAmITool($spec, app(EndpointCaller::class)),
                default => new EndpointTool($spec, app(EndpointCaller::class)),
            };
        }

        $this->tools = $tools;
    }
}
