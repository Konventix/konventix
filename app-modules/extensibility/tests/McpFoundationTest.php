<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Konventix\Extensibility\Http\Middleware\RestrictMcpHost;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0096 AP1: the MCP host, its switch, the discovery documents and the
 * protocol endpoint with the tool registry. OAuth itself is AP2's tests.
 */
beforeEach(function (): void {
    RestrictMcpHost::flush();
});

it('leaves every existing operator with no MCP host and the switch off', function (): void {
    $operator = Operator::factory()->create();

    expect($operator->fresh()->mcp_host)->toBeNull()
        ->and($operator->fresh()->mcp_enabled)->toBeFalse();
});

it('answers nothing on a host that is not an MCP host', function (string $url): void {
    mcpPersonFor(['platform.view-brands']);

    $this->postJson($url, [])->assertNotFound();
})->with(['unknown host' => 'https://nothing.test/mcp', 'console host' => 'https://admin.mcp.test/mcp', 'brand-less localhost' => 'http://localhost/mcp']);

/*
 * Production 0.45.23: an instance without MCP has no Passport keys. The 404
 * was right, but terminating the route's middleware built the token verifier
 * and logged `Invalid key supplied` for every stray POST.
 */
it('answers a stray POST /mcp with 404 and reports nothing on an instance without Passport keys', function (string $url): void {
    instanceOperator();
    config(['passport.private_key' => '', 'passport.public_key' => '']);
    Exceptions::fake();

    $this->postJson($url, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])->assertNotFound();

    Exceptions::assertNothingReported();
})->with(['unknown host' => 'https://nothing.test/mcp', 'brand-less localhost' => 'http://localhost/mcp']);

it('serves no MCP endpoint at all while no host is set', function (): void {
    instanceOperator();

    $this->get('https://mcp.mcp.test/.well-known/oauth-authorization-server')->assertNotFound();
});

it('refuses every MCP and OAuth request with one clear error while the switch is off', function (string $path): void {
    mcpPersonFor(['platform.view-brands'], enabled: false);

    $this->getJson('https://mcp.mcp.test/'.$path)->assertForbidden()->assertJson(['error' => 'mcp_disabled']);
})->with(['.well-known/oauth-authorization-server', '.well-known/oauth-protected-resource', 'mcp']);

it('serves only MCP and OAuth on the MCP host', function (string $path): void {
    mcpPersonFor(['platform.view-brands']);

    $this->get('https://mcp.mcp.test/'.$path)->assertNotFound();
})->with(['v1/me', 'login', '', 'admin', 'metrics', 'caddy/ask']);

it('publishes the discovery documents of an OAuth 2.1 authorization server', function (): void {
    mcpPersonFor([]);

    $this->getJson('https://mcp.mcp.test/.well-known/oauth-protected-resource')->assertOk()->assertJson([
        'resource' => 'https://mcp.mcp.test/mcp',
        'authorization_servers' => ['https://mcp.mcp.test'],
    ]);

    $this->getJson('https://mcp.mcp.test/.well-known/oauth-authorization-server')->assertOk()->assertJson([
        'issuer' => 'https://mcp.mcp.test',
        'code_challenge_methods_supported' => ['S256'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'response_types_supported' => ['code'],
        'token_endpoint_auth_methods_supported' => ['none'],
    ]);
});

it('answers an unauthenticated MCP call with a 401 that points at the protected-resource metadata', function (): void {
    mcpPersonFor([]);

    $this->postJson('https://mcp.mcp.test/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="https://mcp.mcp.test/.well-known/oauth-protected-resource"');

    mcpCall('tools/list', token: 'forged')->assertUnauthorized();
});

it('refuses a browser request to the MCP endpoint', function (): void {
    mcpPersonFor([]);

    $this->postJson('https://mcp.mcp.test/mcp', [], ['Authorization' => 'Bearer valid', 'Origin' => 'https://evil.example'])->assertForbidden();
});

it('initializes and lists the registered tools with honest annotations', function (): void {
    mcpPersonFor(['platform.view-brands']);

    mcpCall('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 't', 'version' => '1']])
        ->assertOk()->assertJsonPath('result.serverInfo.name', 'Konventix');

    $tool = collect(mcpCall('tools/list')->assertOk()->json('result.tools'))->firstWhere('name', 'list_brands');

    expect($tool)->not->toBeNull()
        ->and($tool['annotations']['readOnlyHint'])->toBeTrue()
        ->and($tool['inputSchema']['type'])->toBe('object');
});

it('stops accepting a client at once when the operator switches MCP off', function (): void {
    [$operator] = mcpPersonFor(['platform.view-brands']);

    mcpCall('tools/list')->assertOk();

    $operator->forceFill(['mcp_enabled' => false])->save();

    mcpCall('tools/list')->assertForbidden();
});

it('runs a tool as the person: list_brands answers what their rights allow', function (): void {
    [$operator] = mcpPersonFor(['platform.view-brands']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'alpha']);

    $result = mcpCall('tools/call', ['name' => 'list_brands', 'arguments' => (object) []])->assertOk()->json('result');

    expect($result['isError'])->toBeFalse()
        // Sorted by slug, and the person's world holds other brands with a random one.
        ->and(array_column(json_decode($result['content'][0]['text'], true)['data'], 'slug'))->toContain('alpha')
        ->and($brand)->not->toBeNull();
});

it('turns a refusal into a tool error with no trace and no HTML', function (): void {
    mcpPersonFor([]);

    $result = mcpCall('tools/call', ['name' => 'list_brands', 'arguments' => (object) []])->assertOk()->json('result');

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('forbidden')
        ->not->toContain('<')->not->toContain('.php')->not->toContain('Stack');
});

it('rejects an unknown argument instead of ignoring it', function (): void {
    mcpPersonFor(['platform.view-brands']);

    $result = mcpCall('tools/call', ['name' => 'list_brands', 'arguments' => ['sudo' => true]])->assertOk()->json('result');

    expect($result['isError'])->toBeTrue()->and($result['content'][0]['text'])->toContain('Unknown argument');
});
