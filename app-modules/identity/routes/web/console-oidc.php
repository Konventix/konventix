<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Identity\Http\Controllers\ConsoleOidcController;
use Konventix\Platform\Http\Middleware\EnsureOperatorHost;

/*
 * Console sign-in through OIDC (#534, ADR-0083). The console host only: a
 * brand host answers 404 (EnsureOperatorHost, ADR-0029). One redirect URL
 * to register at the identity provider: https://<admin host>/auth/oidc/callback.
 *
 * Order matters (R13): the module provider loads `routes/web/*.php` sorted
 * by name, so this file registers before identity.php, whose
 * `auth/{provider}/redirect|callback` would otherwise claim these two
 * paths. ConsoleOidcSignInTest pins the match.
 *
 * Own throttle bucket (the third parameter is the key prefix): the default
 * key is the route domain and the address, which the social sign-in routes
 * on the same host share. Staff behind one office address must not lock
 * each other out, nor be locked out by brand-host social sign-ins.
 */
Route::middleware([EnsureOperatorHost::class, 'throttle:30,1,console-oidc'])->group(function (): void {
    Route::get('auth/oidc/redirect', [ConsoleOidcController::class, 'redirect'])
        ->name('console-oidc.redirect');

    Route::get('auth/oidc/callback', [ConsoleOidcController::class, 'callback'])
        ->name('console-oidc.callback');
});
