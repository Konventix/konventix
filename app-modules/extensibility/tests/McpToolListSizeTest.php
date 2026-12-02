<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Extensibility\Mcp\McpServer;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Permissions\PermissionCatalog;

/**
 * #688: what `tools/list` costs a client. Every tool is in every client's
 * context, so one tool growing is a cost times every list. The numbers are
 * the real list (the same JSON a client receives), measured per tool.
 *
 * Budgets are deliberately loose around today's sizes: they stop a tool
 * creeping up, not a new tool arriving. A tool that needs more than the
 * single-tool budget has a schema that should be a smaller endpoint.
 */
final class McpPagingProbe
{
    #[Endpoint(summary: 'A probe')]
    public function index(): JsonResponse
    {
        return response()->json([]);
    }
}

/**
 * Bytes of one tool as the client receives it. 2400 since #823: the door
 * phase's three fields took `update_registration_type` to 2351; the next tool
 * is near 1960. Back to 2300 once the door phase is an endpoint of its own
 * (#825).
 */
const MCP_TOOL_BYTES_BUDGET = 2400;

/** Mean bytes per tool over the whole list: the cost of a typical tool. */
const MCP_TOOL_BYTES_MEAN_BUDGET = 780;

/** @return list<array<string, mixed>> */
function mcpSizeTools(): array
{
    return mcpCall('tools/list')->assertOk()->json('result.tools');
}

/** @param  array<string, mixed>  $tool */
function mcpToolBytes(array $tool): int
{
    return strlen((string) json_encode($tool, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

it('keeps every tool of an operator-level list within the per-tool budget', function (): void {
    RestrictMcpHost::flush();
    [$operator] = mcpPersonFor(mcpListAllCapabilities());
    mcpListModulesOn(Brand::factory()->create(['operator_id' => $operator->getKey()]));

    $tools = mcpSizeTools();
    $bytes = collect($tools)->mapWithKeys(fn (array $tool): array => [$tool['name'] => mcpToolBytes($tool)]);
    $over = $bytes->filter(fn (int $size): bool => $size > MCP_TOOL_BYTES_BUDGET)->all();

    expect(count($tools))->toBeGreaterThan(100)
        ->and($over)->toBe([], 'These tools are over '.MCP_TOOL_BYTES_BUDGET.' bytes in tools/list: shorten the description or split the endpoint.')
        ->and($bytes->avg())->toBeLessThan(MCP_TOOL_BYTES_MEAN_BUDGET);
});

it('keeps a brand role\'s list within the same budgets', function (): void {
    [$operator, $user] = mcpPersonFor([]);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);
    mcpListModulesOn($brand);
    $catalog = app(PermissionCatalog::class);
    mcpListBrandRole($user, $brand, array_values(array_diff($catalog->all(), $catalog->operatorOnly())));

    $tools = mcpSizeTools();
    $bytes = collect($tools)->map(fn (array $tool): int => mcpToolBytes($tool));

    expect(count($tools))->toBeGreaterThan(50)
        ->and($bytes->max())->toBeLessThanOrEqual(MCP_TOOL_BYTES_BUDGET)
        ->and($bytes->avg())->toBeLessThan(MCP_TOOL_BYTES_MEAN_BUDGET);
});

it('repeats no boilerplate in a description or an argument the server already explains', function (): void {
    RestrictMcpHost::flush();
    [$operator] = mcpPersonFor(mcpListAllCapabilities());
    mcpListModulesOn(Brand::factory()->create(['operator_id' => $operator->getKey()]));

    foreach (mcpSizeTools() as $tool) {
        expect($tool['description'])->not->toContain('Pass the brand slug')->not->toContain('Pass `dryRun');

        foreach (['dryRun', 'idempotencyKey'] as $argument) {
            expect(strlen($tool['inputSchema']['properties'][$argument]['description'] ?? ''))->toBeLessThan(80, "{$tool['name']}.{$argument}");
        }
    }
});

it('pages the list past the page limit: every tool exactly once, in order', function (): void {
    RestrictMcpHost::flush();
    $registry = app(McpToolRegistry::class);

    // More tools than one page holds (200), as 0.42.0 will have. Each rides a
    // probe route, so the list renders them like any other.
    foreach (range(1, 230) as $i) {
        $name = sprintf('probe_page_tool_%03d', $i);
        Route::get("v1/{$name}", [McpPagingProbe::class, 'index'])->name("api.v1.{$name}");
        $registry->register(new McpToolSpec($name, 'extensibility', "api.v1.{$name}", "Probe {$i}", capabilities: []));
    }

    Route::getRoutes()->refreshNameLookups();
    app()->forgetInstance(McpServer::class);
    [$operator] = mcpPersonFor(mcpListAllCapabilities());
    mcpListModulesOn(Brand::factory()->create(['operator_id' => $operator->getKey()]));

    $names = [];
    $cursor = null;
    $pages = 0;

    do {
        $result = mcpCall('tools/list', $cursor === null ? [] : ['cursor' => $cursor])->assertOk()->json('result');
        array_push($names, ...array_column($result['tools'], 'name'));
        $cursor = $result['nextCursor'] ?? null;
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($pages)->toBeGreaterThan(1)
        ->and(count($names))->toBe(count(array_unique($names)))
        ->and($names)->toContain('probe_page_tool_001', 'probe_page_tool_230', 'list_brands')
        ->and(count($names))->toBe(count($registry->all()));
});
