<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Symfony\Component\Finder\Finder;

/**
 * A page no browser test opens is a page nobody has seen run (#755). Every
 * Inertia page file must be one the browser walks open (`tests/Browser`:
 * the smoke walk's route list, the extra pages of `walkExtraPages()`), or sit
 * on `tests/Baselines/browser-flow-pages.txt` with the reason: usually the
 * flow test that does open it, or why nothing can.
 *
 * The opened set is found the way the walks find it: each page's own Inertia
 * component, read from the JSON of the answer to the walks' URLs, plus the
 * components the extra definitions declare (the browser checks those when it
 * opens them). The baseline is a ratchet: a page that is opened after all
 * must leave it, a file that is gone must leave it, and a new page that is on
 * neither side fails.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    dryRunSeed($this);
});

/**
 * Every page component, by the name Inertia resolves it with.
 *
 * @return list<string>
 */
function browserCoveragePageFiles(): array
{
    $components = [];

    foreach (array_merge([base_path('resources/js/pages')], glob(base_path('app-modules/*/resources/js/pages'), GLOB_ONLYDIR) ?: []) as $directory) {
        foreach (Finder::create()->files()->in($directory)->name('*.vue') as $file) {
            $components[] = substr($file->getRelativePathname(), 0, -4);
        }
    }

    sort($components);

    return $components;
}

/**
 * @return array<string, string> component => reason
 */
function browserCoverageBaseline(): array
{
    $baseline = [];

    foreach (file(base_path('tests/Baselines/browser-flow-pages.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (str_starts_with($line, '#')) {
            continue;
        }

        [$component, $reason] = array_pad(explode("\t", $line, 2), 2, '');
        $baseline[$component] = trim($reason);
    }

    return $baseline;
}

it('has a browser test for every page, or a reason on the list', function (): void {
    $opened = collect(walkConsoleTargets($this))
        ->merge(walkBrandTargets($this, 'sxlan'))
        ->merge(walkBrandTargets($this, 'xpertise'))
        ->pluck('component')
        ->merge(array_column(walkExtraPages(), 'component'))
        ->unique()
        ->all();

    $files = browserCoveragePageFiles();
    $baseline = browserCoverageBaseline();

    $untested = array_values(array_diff($files, $opened, array_keys($baseline)));
    $stale = array_values(array_intersect(array_keys($baseline), $opened));
    $gone = array_values(array_diff(array_keys($baseline), $files));
    $noReason = array_keys(array_filter($baseline, fn (string $reason): bool => $reason === ''));

    expect($untested)->toBe([], 'No browser test opens these pages. Walk them (tests/Browser/WalkExtras.php) or add them to tests/Baselines/browser-flow-pages.txt as "<component><TAB><reason, naming the flow test that opens it>".')
        ->and($stale)->toBe([], 'A browser walk opens these now: remove them from tests/Baselines/browser-flow-pages.txt.')
        ->and($gone)->toBe([], 'These pages no longer exist: remove them from tests/Baselines/browser-flow-pages.txt.')
        ->and($noReason)->toBe([], 'Every entry on tests/Baselines/browser-flow-pages.txt needs a reason.');
});
