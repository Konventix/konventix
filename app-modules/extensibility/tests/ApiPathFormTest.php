<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Support\Str;

/**
 * D-V1-01: a state change on `/v1` is a colon on the resource,
 * `shifts/{shift}:publish`, not a verb as the next path segment. A path is a
 * contract once it is released, and six slash forms reached develop in the
 * 0.42.0 run before this test existed.
 *
 * It looks for verbs, so a noun below a resource (`notes`, `members`) stays
 * free, and so does a marker you set and remove: POST and DELETE on one path,
 * like a room's `lock`.
 */
it('spells a state change on /v1 with a colon, not as a path segment', function (): void {
    $verbs = [
        'accept', 'activate', 'apply', 'approve', 'archive', 'assign', 'ban', 'block', 'cancel', 'check',
        'close', 'complete', 'confirm', 'deactivate', 'decide', 'disable', 'draw', 'duplicate', 'enable',
        'finish', 'hide', 'lock', 'merge', 'move', 'open', 'publish', 'reduce', 'refund', 'refuse', 'reject',
        'release', 'reopen', 'restore', 'retire', 'revoke', 'send', 'start', 'submit', 'suspend', 'unassign',
        'unban', 'unblock', 'unhide', 'unlock', 'unpublish', 'void', 'withdraw',
    ];

    // Released since 0.23.0, so it keeps its path (D-V1-01).
    $released = ['v1/brands/{brand}/coupons/{coupon}/disable'];

    $routes = collect(Routes::getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'v1/'));

    $removable = $routes
        ->filter(fn (Route $route): bool => in_array('DELETE', $route->methods(), true))
        ->map(fn (Route $route): string => $route->uri());

    $slashForms = $routes
        ->filter(fn (Route $route): bool => in_array('POST', $route->methods(), true))
        ->map(fn (Route $route): string => $route->uri())
        ->reject(fn (string $uri): bool => in_array($uri, $released, true) || $removable->contains($uri))
        ->filter(fn (string $uri): bool => in_array(Str::before(Str::afterLast($uri, '/'), '-'), $verbs, true))
        ->values()
        ->all();

    expect($slashForms)->toBe([]);
});
