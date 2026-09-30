<?php

declare(strict_types=1);

/*
 * The operator console's channel authorisation (#374, D-RVB-04). Loaded by
 * the base ModuleServiceProvider from `routes/admin/`, wrapped in `web`, the
 * operator-host guard, `auth`, `ResolveConsoleScope` and
 * `can:platform.access-admin`, prefix `admin` — declare the bare route here,
 * never re-apply those. Not `/broadcasting/auth`: the framework registers
 * that path for every host, and a second route on it would replace the
 * brand hosts' one. CSRF is skipped exactly as the framework's own
 * broadcast route skips it.
 */

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Controllers\Admin\ConsoleBroadcastAuthController;

Route::post('/broadcasting/auth', ConsoleBroadcastAuthController::class)
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('admin.broadcasting.auth');
