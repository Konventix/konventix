<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Http\Request;
use Konventix\Platform\Caching\GuestPageCache;

/*
 * The page cache keys entries by the asset version Inertia compares. A module
 * may not import the host's middleware (ArchitectureTest), so the pin that
 * both compute the same value lives here in the root suite.
 */
it('computes the asset version Inertia compares', function (): void {
    $request = Request::create('/news');

    expect(app(GuestPageCache::class)->assetVersion($request))
        ->toBe((string) app(HandleInertiaRequests::class)->version($request));
});
