<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * ADR-0015 throughout Sponsoring (spec Part D, slice 10): every write an
 * AuthorizingAction through the dispatcher, every console read a Query, and a
 * controller neither checks a gate itself nor reaches past the Query to a
 * model. Read from source text, so a new file is covered the moment it exists.
 *
 * `Queries/VisibleSponsors` is the one rule every public surface (hub card,
 * page blocks, event landing) shows sponsors by (D-SPO-04) — a service for
 * Platform extension points, not a console read, so it is the only file in
 * `Queries/` that is not a `Query`.
 *
 * @return array<string, string> relative path => contents
 */
function sponsoringArchSources(string $relative): array
{
    $path = base_path('app-modules/sponsoring/src/'.$relative);

    if (! is_dir($path)) {
        return [];
    }

    $files = [];

    foreach (Finder::create()->files()->in($path)->name('*.php') as $file) {
        $files[str_replace(base_path().'/', '', (string) $file->getRealPath())] = $file->getContents();
    }

    ksort($files);

    return $files;
}

it('makes every Sponsoring action an authorizing action with a row rule', function (): void {
    $violations = [];

    foreach (sponsoringArchSources('Actions') as $path => $source) {
        if (str_contains($path, '/Actions/Concerns/')) {
            continue;
        }

        if (preg_match('/^final\s+class\s+\w+[^{]*\bimplements\b(?=[^{]*\bAuthorizesRows\b)(?=[^{]*\bAuthorizingAction\b)/m', $source) !== 1) {
            $violations[] = $path;
        }
    }

    expect(sponsoringArchSources('Actions'))->not->toBeEmpty();
    expect($violations)->toBe([], "Every class in sponsoring/src/Actions implements AuthorizesRows and AuthorizingAction (ADR-0015):\n".implode("\n", $violations));
});

it('keeps Sponsoring controllers on the dispatcher', function (): void {
    $models = array_map(
        static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
        array_keys(sponsoringArchSources('Models')),
    );
    $violations = [];

    foreach (sponsoringArchSources('Http/Controllers') as $path => $source) {
        foreach (['->authorize(', '->handle('] as $needle) {
            if (str_contains($source, $needle)) {
                $violations[] = "{$path} uses {$needle}";
            }
        }

        // `\bGate::` — `ModuleGate::isActiveForBrand()` is the explicit-brand
        // module gate the console needs and is not the Gate facade.
        if (preg_match('/\bGate::/', $source) === 1) {
            $violations[] = "{$path} uses the Gate facade";
        }

        foreach ($models as $model) {
            if (preg_match('/\b'.preg_quote($model, '/').'::/', $source) === 1) {
                $violations[] = "{$path} queries {$model} directly instead of through a Query";
            }
        }
    }

    expect(sponsoringArchSources('Http/Controllers'))->not->toBeEmpty()
        ->and($models)->not->toBeEmpty();
    expect($violations)->toBe([], implode("\n", $violations));
});

it('runs every Sponsoring console read through a Query', function (): void {
    expect(sponsoringArchSources('Queries'))->not->toBeEmpty();

    foreach (sponsoringArchSources('Queries') as $path => $source) {
        if (str_ends_with($path, '/VisibleSponsors.php')) {
            continue;
        }

        expect(preg_match('/\bimplements\s+Query\b/', $source))->toBe(1, "{$path} must implement Konventix\\Platform\\Authorization\\Query");
    }
});
