<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * The smoke test (#754): every operator console screen and every public and
 * account screen of both seeded archetypes, opened in a real browser.
 *
 * The page list is the route table's, exactly as `DryRunTest` takes it, with
 * the same seed and the same parameter binding (`tests/DryRunHelpers.php`), so
 * a screen added tomorrow is opened tomorrow without editing this file. What
 * this proves that `DryRunTest` cannot: the page's JavaScript loads, hydrates
 * and runs. A split chunk that 404s, a component that throws on mount or a
 * rejected promise on load shows up here and nowhere in the HTTP-level suite.
 *
 * A route that is not an HTML page (a download, an export, a JSON poll) is
 * recognised by its answer and left to `DryRunTest`, which already requires
 * it to answer.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    dryRunSeed($this);
});

it('opens every operator console screen without a JavaScript or console error', function (): void {
    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    // As in production, where the console is rendered by the browser alone
    // (`INERTIA_SSR_CONSOLE`, ADR-0049 §6). phpunit.xml switches it on so
    // that DryRunTest renders every console screen on the server, and a
    // browser hydrating server-rendered console markup reports mismatches
    // no operator ever sees.
    config(['inertia.ssr.console' => false]);

    // The page list is shared with the phone walk and the coverage guard
    // (`tests/Browser/Walk.php`).
    $targets = walkConsoleTargets($this);
    $failures = [];
    $opened = count($targets);

    foreach ($targets as $target) {
        if (($problems = browserProblems(browserUrlFrom($target['url']))) !== []) {
            $failures[] = "{$target['name']} ({$target['url']}):\n    ".implode("\n    ", $problems);
        }
    }

    // A filter that stopped matching would pass by opening nothing.
    expect($opened)->toBeGreaterThanOrEqual(40);
    expect($failures)->toBe([]);
});

it('opens every public and account screen of a brand without a JavaScript or console error', function (string $slug): void {
    $this->actingAs(walkMember(Brand::query()->firstWhere('slug', $slug)));

    $targets = walkBrandTargets($this, $slug);
    $failures = [];
    $opened = count($targets);

    foreach ($targets as $target) {
        if (($problems = browserProblems(browserUrlFrom($target['url']))) !== []) {
            $failures[] = "{$target['name']} ({$target['url']}):\n    ".implode("\n    ", $problems);
        }
    }

    expect($opened)->toBeGreaterThanOrEqual(10);
    expect($failures)->toBe([]);
})->with(['sxlan', 'xpertise']);
