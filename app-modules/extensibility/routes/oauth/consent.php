<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Extensibility\Http\Controllers\Mcp\ConsentController;

/*
 * The consent screen of the MCP host's OAuth server (ADR-0096), on the
 * operator's CONSOLE host: the normal sign-in lives there. Loaded by
 * ExtensibilityServiceProvider with the web group, the operator-host check and
 * `auth` + `verified`; nothing here is reachable on a brand host (404).
 */
Route::get('oauth/mcp/authorize', [ConsentController::class, 'show'])->name('mcp.consent.show');
Route::post('oauth/mcp/authorize', [ConsentController::class, 'decide'])->middleware('throttle:20,1')->name('mcp.consent.decide');
