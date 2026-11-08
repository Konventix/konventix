<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * The same walk as `SmokeTest`, at phone size (#755): every console, public
 * and account screen of both demo brands, plus the screens the route table
 * does not reach (`walkExtraPages()`), each on an iPhone 15 (390 x 844).
 *
 * A report, not a verdict per page. For every page it records whether the
 * document scrolls sideways (a table inside its own scroll box is fine) and
 * which elements stick out when it does, whether the main landmark is there
 * and has a body, and takes a full-page screenshot. `walkWriteReport()`
 * writes `report.json` and a gallery (`index.html`) beside the screenshots
 * when the file is done, and the CI job keeps them. The test fails only when
 * the walk itself breaks, or opens so few pages that it tested nothing; what
 * the pages look like is for whoever reads the gallery.
 */
pest()->group('mobile');

beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    dryRunSeed($this);
});

afterAll(function (): void {
    walkWriteReport();
});

it('walks the operator console on a phone', function (): void {
    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    // As in production: the console is rendered by the browser alone.
    config(['inertia.ssr.console' => false]);

    $targets = walkConsoleTargets($this);

    foreach ($targets as $target) {
        walkVisitPhone([...$target, 'url' => browserUrlFrom($target['url'])]);
    }

    // A filter that stopped matching would pass by opening nothing.
    expect(count($targets))->toBeGreaterThanOrEqual(40);
});

it('walks the public and account screens of a brand on a phone', function (string $slug): void {
    $this->actingAs(walkMember(Brand::query()->firstWhere('slug', $slug)));

    $targets = walkBrandTargets($this, $slug);

    foreach ($targets as $target) {
        walkVisitPhone([...$target, 'name' => $slug.' '.$target['name'], 'url' => browserUrlFrom($target['url'])]);
    }

    expect(count($targets))->toBeGreaterThanOrEqual(10);
})->with(['sxlan', 'xpertise']);

it('walks the screens the route table does not reach on a phone', function (): void {
    config(['inertia.ssr.console' => false]);

    $brand = Brand::query()->firstWhere('slug', 'sxlan');
    $definitions = walkExtraPages();
    $opened = 0;

    foreach ($definitions as $definition) {
        $prepared = walkPrepare($this, $definition, $brand);

        walkActAs($this, $prepared['actor']);

        $row = walkVisitPhone([
            'group' => $definition['group'],
            'name' => $definition['name'],
            'component' => $definition['component'],
            'url' => browserUrl($prepared['path'], $prepared['host']),
        ], $prepared['drive'] ?? null);

        // The page must be the one the definition says it is: a drifted
        // definition would walk some other screen and report it as this one.
        expect($row['component'])->toBe($definition['component'], $definition['name']);

        $opened++;
    }

    expect($opened)->toBe(count($definitions))->toBeGreaterThanOrEqual(10);
});

it('sees a page that scrolls sideways, a table in its own box and a clipped one for what they are', function (): void {
    $page = browserOpen(browserUrl('/login', 'sxlan.localhost'), $context, walkPhone(), ['deviceScaleFactor' => 1]);
    $page->waitForEvent('networkidle');

    $measure = function (string $body) use ($page): array {
        $page->page()->setContent('<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body style="margin:0">'.$body.'</body></html>');

        return (array) $page->page()->evaluate(walkMeasureScript());
    };

    $wide = $measure('<main><div id="fine" style="width:300px">ok</div><div id="wide" style="width:600px">too wide</div></main>');
    $scrolling = $measure('<main><div style="overflow-x:auto"><table style="width:900px"><tr><td>a</td></tr></table></div></main>');
    $clipped = $measure('<main style="overflow-x:hidden"><div id="cut" style="width:600px">cut off</div></main>');
    $context->close();

    expect($wide['overflowBy'])->toBe(210)
        ->and($wide['culprits'][0]['selector'])->toBe('div#wide')
        ->and($wide['culprits'][0]['right'])->toBe(600)
        ->and($scrolling['overflowBy'])->toBe(0)
        ->and($scrolling['culpritCount'])->toBe(0)
        ->and($clipped['overflowBy'])->toBe(0)
        ->and($clipped['clippedCount'])->toBe(1)
        ->and($clipped['culprits'][0]['selector'])->toBe('div#cut');
});

it('writes gallery links that work from the folder the gallery sits in', function (): void {
    $row = [
        'number' => '001', 'group' => 'console', 'name' => 'Example', 'url' => '/admin/example', 'screenshot' => 'mobile/001-console-Example.png',
        'findings' => [], 'priority' => 2, 'culprits' => [], 'culpritCount' => 0,
    ];

    // index.html sits inside mobile/, so a path with the folder in it 404s.
    expect(walkGalleryHtml([$row], []))
        ->toContain('src="001-console-Example.png"')
        ->toContain('href="001-console-Example.png"')
        ->not->toContain('mobile/001');
});

it('has no finding outside the accepted baseline, and no accepted finding that is gone', function (): void {
    // Runs after the walks above and judges what they collected; on its own
    // (a --filter) there is nothing to judge.
    if (count(walkRows()) < 100) {
        $this->markTestSkipped('The walks did not run in this process.');
    }

    $result = walkUnacceptedFindings(walkRows());

    expect($result['new'])->toBe([], 'Fix the page, or accept the finding with a reason in tests/Baselines/mobile-walk-accepted.txt')
        ->and($result['stale'])->toBe([], 'Gone from the walk: remove the line from tests/Baselines/mobile-walk-accepted.txt');
});
