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
 */
Route::middleware([EnsureOperatorHost::class, 'throttle:10,1'])->group(function (): void {
    Route::get('auth/oidc/redirect', [ConsoleOidcController::class, 'redirect'])
        ->name('console-oidc.redirect');

    Route::get('auth/oidc/callback', [ConsoleOidcController::class, 'callback'])
        ->name('console-oidc.callback');
});
