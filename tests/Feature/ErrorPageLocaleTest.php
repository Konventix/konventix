<?php

declare(strict_types=1);

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #338 "Fehler", #325: an unknown path 404s in the router before
 * ResolveBrand — and therefore SetRequestLocale — ever run, because neither
 * is in the global middleware stack, only prepended/appended to the `web`
 * group, which only runs once a route has matched. Without the
 * bootstrap/app.php `withExceptions` render hook, the error page renders in
 * config('app.locale') ('en') regardless of which brand's host the request
 * named.
 */
it("renders the 404 page in the brand's language on an unknown path", function (): void {
    $host = 'de-brand.error-locale.test';

    Brand::factory()->withDomain($host)->create(['locale' => 'de']);

    $response = $this->get("https://{$host}/does-not-exist");

    $response->assertNotFound();
    $response->assertSee('lang="de"', escape: false);
});

it("renders a 404 on the operator host in the operator's language", function (): void {
    $host = 'admin.error-locale.test';

    Operator::factory()->create(['locale' => 'de'])
        ->forceFill(['admin_host' => $host])
        ->save();

    $response = $this->get("https://{$host}/does-not-exist");

    $response->assertNotFound();
    $response->assertSee('lang="de"', escape: false);
});
