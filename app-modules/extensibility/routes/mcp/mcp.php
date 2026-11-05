<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Extensibility\Http\Controllers\Mcp\AuthorizeRedirectController;
use Konventix\Extensibility\Http\Controllers\Mcp\DiscoveryController;
use Konventix\Extensibility\Http\Controllers\Mcp\McpEndpointController;
use Konventix\Extensibility\Http\Controllers\Mcp\RegisterClientController;
use Konventix\Extensibility\Http\Controllers\Mcp\RevokeController;
use Konventix\Extensibility\Http\Controllers\Mcp\TokenController;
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

Route::match(['GET', 'DELETE'], 'mcp', [McpEndpointController::class, 'notAllowed'])->name('mcp.endpoint.not-allowed');
Route::post('mcp', McpEndpointController::class)
    ->middleware(['mcp-api', ReorderJsonAccept::class])
    ->name('mcp.endpoint');

/*
 * OAuth 2.1 endpoints of the MCP host (ADR-0096). The authorization endpoint
 * only hands over to the console host, where the person signs in and consents.
 */
Route::get('oauth/authorize', AuthorizeRedirectController::class)->middleware('throttle:mcp-authorize')->name('mcp.oauth.authorize');
Route::post('oauth/register', RegisterClientController::class)->middleware(['throttle:mcp-register', 'throttle:mcp-register-operator'])->name('mcp.oauth.register');
Route::post('oauth/token', TokenController::class)->middleware('throttle:mcp-token')->name('mcp.oauth.token');
Route::post('oauth/revoke', RevokeController::class)->middleware('throttle:mcp-token')->name('mcp.oauth.revoke');
