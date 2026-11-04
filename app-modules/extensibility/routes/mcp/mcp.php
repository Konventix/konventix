<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Extensibility\Http\Controllers\Mcp\DiscoveryController;
use Konventix\Extensibility\Http\Controllers\Mcp\McpEndpointController;
use Laravel\Mcp\Server\Middleware\ReorderJsonAccept;

/*
 * The MCP host (D-MCP-06, ADR-0096): MCP and its OAuth endpoints, nothing
 * else. Loaded by ExtensibilityServiceProvider under the `mcp-host` group
 * (host → operator → switch). Stateless: no session, cookies or CSRF.
 *
 * Discovery is served at the host root and at the path-suffixed locations
 * RFC 9728 / RFC 8414 clients try for the `/mcp` resource.
 */
Route::get('.well-known/oauth-protected-resource', [DiscoveryController::class, 'resource'])->name('mcp.discovery.resource');
Route::get('.well-known/oauth-protected-resource/mcp', [DiscoveryController::class, 'resource']);
Route::get('.well-known/oauth-authorization-server', [DiscoveryController::class, 'authorizationServer'])->name('mcp.discovery.server');
Route::get('.well-known/oauth-authorization-server/mcp', [DiscoveryController::class, 'authorizationServer']);

Route::get('mcp', [McpEndpointController::class, 'notAllowed']);
Route::delete('mcp', [McpEndpointController::class, 'notAllowed']);
Route::post('mcp', McpEndpointController::class)
    ->middleware(['mcp-api', ReorderJsonAccept::class])
    ->name('mcp.endpoint');
