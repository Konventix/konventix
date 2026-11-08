<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Platform\Models\Brand;

/**
 * The screens the route-table smoke walk cannot reach (#755): the signed-out
 * ones, a login that ends at the second factor, the pay pages, the expired
 * links, the refusals and the live screens. Each is opened on the desktop
 * screen, must answer with the Inertia component its definition names
 * (`walkExtraPages()`), and must raise no JavaScript or console error.
 * One test per page, so a failure names it and `--filter` runs it alone.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    dryRunSeed($this);
});

it('opens a screen the smoke walk does not reach without a JavaScript or console error', function (string $name): void {
    config(['inertia.ssr.console' => false]);

    $definition = collect(walkExtraPages())->firstWhere('name', $name);
    $prepared = walkPrepare($this, $definition, Brand::query()->firstWhere('slug', 'sxlan'));

    walkActAs($this, $prepared['actor']);

    $page = browserOpen(browserUrl($prepared['path'], $prepared['host']), $context);
    $page->waitForEvent('networkidle');

    if (isset($prepared['drive'])) {
        $prepared['drive']($page);
        $page->waitForEvent('networkidle');
    } else {
        // The page's own JSON, as the Inertia client reads it.
        expect($page->page()->evaluate('(() => { try { return JSON.parse(document.querySelector(\'script[data-page="app"]\').textContent).component; } catch (e) { return null; } })()'))
            ->toBe($definition['component']);
    }

    $problems = browserCollectProblems($page);
    $context->close();

    expect($problems)->toBe([]);
})->with(array_column(walkExtraPages(), 'name'));
