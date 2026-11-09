<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * The same walk as `SmokeTest`, at three screen sizes (#755, #761): a phone
 * (iPhone 15, 390 x 844), half a desktop window (960 x 1080) and a full one
 * (1920 x 1080). Every console, public and account screen of both demo
 * brands, plus the screens the route table does not reach
 * (`walkExtraPages()`), at each size.
 *
 * A report, not a verdict per page. For every page it records whether the
 * document scrolls sideways (a table inside its own scroll box is fine) and
 * which elements stick out when it does, whether a control lies under a fixed
 * or sticky element at the bottom of the page, whether the main landmark is
 * there and has a body, and takes a full-page screenshot.
 * `walkWriteReport()` writes `report.json` and a gallery (`index.html`) per
 * size beside the screenshots when the file is done, and the CI job keeps
 * them. The walks fail only when the walk itself breaks or opens so few pages
 * that it tested nothing; what the pages look like is for whoever reads the
 * gallery, and the last test fails on a finding that is not on the accepted
 * baseline.
 *
 * `WALK_SIZES` (comma separated size names) limits a process to some sizes:
 * the CI matrix runs one per job.
 */
pest()->group('walk');

beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    dryRunSeed($this);
});

afterAll(function (): void {
    walkWriteReport();
});

it('walks the operator console', function (string $size): void {
    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    // As in production: the console is rendered by the browser alone.
    config(['inertia.ssr.console' => false]);

    $targets = walkConsoleTargets($this);

    foreach ($targets as $target) {
        walkVisit($size, [...$target, 'url' => browserUrlFrom($target['url'])]);
    }

    // A filter that stopped matching would pass by opening nothing.
    expect(count($targets))->toBeGreaterThanOrEqual(40);
})->with(walkSelectedSizes());

it('walks the public and account screens of a brand', function (string $slug, string $size): void {
    $this->actingAs(walkMember(Brand::query()->firstWhere('slug', $slug)));

    $targets = walkBrandTargets($this, $slug);

    foreach ($targets as $target) {
        walkVisit($size, [...$target, 'name' => $slug.' '.$target['name'], 'url' => browserUrlFrom($target['url'])]);
    }

    expect(count($targets))->toBeGreaterThanOrEqual(10);
})->with(['sxlan', 'xpertise'])->with(walkSelectedSizes());

it('walks the screens the route table does not reach', function (string $size): void {
    config(['inertia.ssr.console' => false]);

    $brand = Brand::query()->firstWhere('slug', 'sxlan');
    $definitions = walkExtraPages();
    $opened = 0;

    foreach ($definitions as $definition) {
        $prepared = walkPrepare($this, $definition, $brand);

        walkActAs($this, $prepared['actor']);

        $row = walkVisit($size, [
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
})->with(walkSelectedSizes());

it('sees a page that scrolls sideways, a table in its own box and a clipped one for what they are', function (): void {
    $page = browserOpen(browserUrl('/login', 'sxlan.localhost'), $context, walkSizes()['phone']['device'], walkSizes()['phone']['context']);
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

it('finds a control that a fixed corner button covers where scrolling cannot uncover it, and none that scrolls away', function (): void {
    $page = browserOpen(browserUrl('/login', 'sxlan.localhost'), $context, walkSizes()['phone']['device'], walkSizes()['phone']['context']);
    $page->waitForEvent('networkidle');

    $measure = function (string $body) use ($page): array {
        $page->page()->setContent('<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body style="margin:0">'.$body.'</body></html>');

        return (array) $page->page()->evaluate(walkObstructionScript());
    };

    $corner = '<button id="corner" style="position:fixed;right:0;bottom:0;width:120px;height:60px;z-index:10">Feedback</button>';
    $page3000 = '<div style="position:relative;height:3000px">';

    // A link in the last row, in the corner the button sits in: the end of the
    // page cannot slide out from under it.
    $lastRow = $measure($page3000.'<a id="last" href="#" style="position:absolute;right:10px;top:2960px">last row</a></div>'.$corner);
    // The same link at the top of the page: covered at the start, but scrolled
    // away by the time the bottom is reached.
    $scrollsAway = $measure($page3000.'<a id="early" href="#" style="position:absolute;right:10px;top:790px">early</a></div>'.$corner);
    // A save bar that is fixed itself, under the button at every position.
    $barLink = $measure('<div style="position:fixed;left:0;right:0;bottom:0;height:60px"><a id="save" href="#" style="position:absolute;right:10px;top:20px">Save</a></div>'.$corner);
    // A sticky header over the top of the viewport at the bottom: scrolling up
    // moves the link out from under it, and a link inside the cover is no victim.
    $header = $measure($page3000.'<a id="under" href="#" style="position:absolute;left:10px;top:2200px">under the header</a></div>'
        .'<header style="position:fixed;top:0;left:0;right:0;height:60px;background:#eee"><a id="home" href="#">home</a></header>');
    $context->close();

    expect($lastRow['obstructionCount'])->toBe(1)
        ->and($lastRow['obstructions'][0]['selector'])->toBe('a#last')
        ->and($lastRow['obstructions'][0]['by']['selector'])->toBe('button#corner')
        ->and($lastRow['obstructions'][0]['by']['text'])->toBe('Feedback')
        ->and($scrollsAway['obstructionCount'])->toBe(0)
        ->and($barLink['obstructionCount'])->toBe(1)
        ->and($barLink['obstructions'][0]['selector'])->toBe('a#save')
        ->and($barLink['obstructions'][0]['stuck'])->toBeTrue()
        ->and($header['obstructionCount'])->toBe(0);
});

it('writes gallery links that work from the folder the gallery sits in', function (): void {
    $row = [
        'number' => '001', 'group' => 'console', 'name' => 'Example', 'url' => '/admin/example', 'screenshot' => 'phone/001-console-Example.png',
        'findings' => [], 'priority' => 2, 'culprits' => [], 'culpritCount' => 0, 'obstructions' => [], 'obstructionCount' => 0, 'obstructionShot' => null,
    ];

    // index.html sits inside phone/, so a path with the folder in it 404s.
    expect(walkGalleryHtml([$row], [], 'phone'))
        ->toContain('src="001-console-Example.png"')
        ->toContain('href="001-console-Example.png"')
        ->not->toContain('phone/001');
});

it('has no finding outside the accepted baseline, and no accepted finding that is gone', function (): void {
    // Runs after the walks above and judges what they collected, size by size;
    // on its own (a --filter) there is nothing to judge.
    $sizes = array_values(array_filter(array_keys(walkSizes()), fn (string $size): bool => count(walkRowsOf($size)) >= 100));

    if ($sizes === []) {
        $this->markTestSkipped('The walks did not run in this process.');
    }

    $result = walkUnacceptedFindings(walkRows(), $sizes);

    expect($result['new'])->toBe([], 'Fix the page, or accept the finding with a reason in tests/Baselines/layout-walk-accepted.txt')
        ->and($result['stale'])->toBe([], 'Gone from the walk: remove the line from tests/Baselines/layout-walk-accepted.txt');
});
