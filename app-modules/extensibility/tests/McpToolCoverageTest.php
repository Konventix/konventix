<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Konventix\Extensibility\Mcp\EndpointCaller;
use Konventix\Extensibility\Mcp\EndpointDescription;
use Konventix\Extensibility\Mcp\EndpointTool;
use Konventix\Extensibility\Mcp\ToolCapabilities;
use Konventix\Extensibility\OpenApi\OpenApiGenerator;
use Konventix\Platform\Mcp\McpToolRegistry;

/**
 * D-MCP-01, AC "Jeder /v1-Endpunkt hat ein Tool": the registry is compared
 * with the route list, so a `/v1` endpoint added without a tool — or without
 * a reasoned exemption — fails the build, and so does a tool whose route is gone.
 */

/** @return array<string, string> route name => why it has no tool */
function mcpToolExemptions(): array
{
    return [
        'api.v1.openapi' => 'The tool list is the description: every tool schema is generated from it, and the document (400 KB) exceeds a tool answer.',
        'api.v1.brands.media.store' => 'A file upload is a binary multipart part, which a tool call does not carry (operator\'s decision, #736); the sponsor logo journey is API-only.',
    ];
}

/** @return list<Route> */
function mcpV1Routes(): array
{
    return array_values(array_filter(
        Routes::getRoutes()->getRoutes(),
        static fn (Route $route): bool => str_starts_with($route->uri(), 'v1/') || $route->uri() === 'v1',
    ));
}

it('gives every /v1 endpoint a tool, or a stated reason not to', function (): void {
    $tooled = collect(app(McpToolRegistry::class)->all())->pluck('route')->all();
    $missing = [];

    foreach (mcpV1Routes() as $route) {
        $name = (string) $route->getName();

        if (! in_array($name, $tooled, true) && ! array_key_exists($name, mcpToolExemptions())) {
            $missing[] = ($route->methods()[0] ?? '?').' '.$route->uri().' ('.($name ?: 'unnamed').')';
        }
    }

    expect($missing)->toBe([], 'These /v1 endpoints have no MCP tool: register one in the owning module\'s registerMcpTools().');
});

it('keeps the exemptions and the tools honest', function (): void {
    $routes = collect(mcpV1Routes())->map(fn (Route $r): string => (string) $r->getName())->all();

    foreach (array_keys(mcpToolExemptions()) as $name) {
        expect($routes)->toContain($name);
        expect(collect(app(McpToolRegistry::class)->all())->pluck('route')->all())->not->toContain($name);
    }

    foreach (app(McpToolRegistry::class)->all() as $spec) {
        expect(in_array($spec->route, $routes, true))->toBeTrue("Tool {$spec->name} names a /v1 route that does not exist.");
    }
});

it('derives a self-contained input schema for every tool', function (): void {
    foreach (app(McpToolRegistry::class)->all() as $spec) {
        $route = Routes::getRoutes()->getByName($spec->route);
        $description = EndpointDescription::of($route, app(OpenApiGenerator::class));
        $schema = json_encode($description->inputSchema(), JSON_UNESCAPED_SLASHES);

        expect($description->inputSchema()['type'])->toBe('object');
        // Every reference points inside the schema's own $defs.
        preg_match_all('/"\$ref":"([^"]+)"/', (string) $schema, $refs);

        foreach ($refs[1] as $ref) {
            expect($ref)->toStartWith('#/$defs/');
            expect($description->defs)->toHaveKey(basename($ref));
        }
    }
});

it('annotates reads as read only and every other tool as not', function (): void {
    foreach (app(McpToolRegistry::class)->all() as $spec) {
        $route = Routes::getRoutes()->getByName($spec->route);
        $tool = new EndpointTool($spec, app(EndpointCaller::class));
        $annotations = $tool->annotations();

        if (in_array('GET', $route->methods(), true)) {
            expect($annotations['readOnlyHint'])->toBeTrue("{$spec->name}");
            expect($annotations)->not->toHaveKey('destructiveHint');
        } else {
            expect($annotations['readOnlyHint'])->toBeFalse("{$spec->name}");
            expect($annotations)->toHaveKeys(['destructiveHint', 'idempotentHint']);
        }

        if (in_array('DELETE', $route->methods(), true)) {
            expect($annotations['destructiveHint'])->toBeTrue();
        }
    }
});

it('offers dryRun exactly where the endpoint can run dry, and idempotencyKey on every POST', function (): void {
    foreach (app(McpToolRegistry::class)->all() as $spec) {
        $route = Routes::getRoutes()->getByName($spec->route);
        $description = EndpointDescription::of($route, app(OpenApiGenerator::class));

        expect($description->hasDryRun())->toBe((bool) ($route->defaults['dryRunSafe'] ?? false), $spec->name);
        expect(isset($description->properties['idempotencyKey']))->toBe(in_array('POST', $route->methods(), true), $spec->name);
    }
});

it('knows what each tool needs to be listed: derived from its endpoint, or stated as none', function (): void {
    foreach (app(McpToolRegistry::class)->all() as $spec) {
        if ($spec->capabilities !== null) {
            continue;
        }

        // A controller whose dispatches the scan cannot see would list its tool to everyone with a role:
        // say so on the spec (`capabilities: []`) or make the endpoint's Action/Query visible to the scan.
        expect(ToolCapabilities::derived($spec->route))->not->toBe([], "{$spec->name} derives no capability from its endpoint; pass `capabilities: [...]` or `[]` on its McpToolSpec.");
    }
});
