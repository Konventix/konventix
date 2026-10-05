<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * D-GOP-15: ADR-0015 throughout GameOps, not the legacy "Gate in the
 * controller" deviation other modules still carry. Every write is an
 * AuthorizingAction reached through the dispatcher, every console read a
 * Query, and a controller neither checks a gate itself nor reaches past the
 * Query to a model.
 *
 * Read from source text like `tests/Unit/ArchitectureTest.php`, so a new
 * file is covered the moment it exists.
 *
 * @return array<string, string> relative path => contents
 */
function gameOpsArchSources(string $relative): array
{
    $path = base_path('app-modules/game-ops/src/'.$relative);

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

it('makes every GameOps action an authorizing action', function (): void {
    $violations = [];

    foreach (gameOpsArchSources('Actions') as $path => $source) {
        if (str_contains($path, '/Actions/Concerns/')) {
            continue;
        }

        if (preg_match('/^final\s+class\s+\w+[^{]*\bimplements\b[^{]*\bAuthorizingAction\b/m', $source) !== 1) {
            $violations[] = $path;
        }
    }

    expect(gameOpsArchSources('Actions'))->not->toBeEmpty();
    expect($violations)->toBe([], "Every class in game-ops/src/Actions implements AuthorizingAction (D-GOP-15):\n".implode("\n", $violations));
});

it('keeps GameOps controllers on the dispatcher', function (): void {
    $models = array_map(
        static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
        array_keys(gameOpsArchSources('Models')),
    );
    $violations = [];

    foreach (gameOpsArchSources('Http/Controllers') as $path => $source) {
        foreach (['Gate::authorize', '->authorize(', '->handle('] as $needle) {
            if (str_contains($source, $needle)) {
                $violations[] = "{$path} uses {$needle}";
            }
        }

        foreach ($models as $model) {
            if (preg_match('/\b'.preg_quote($model, '/').'::/', $source) === 1) {
                $violations[] = "{$path} queries {$model} directly instead of through a Query";
            }
        }
    }

    expect(gameOpsArchSources('Http/Controllers'))->not->toBeEmpty()
        ->and($models)->not->toBeEmpty();
    expect($violations)->toBe([], implode("\n", $violations));
});

it('runs every GameOps console read through a Query', function (): void {
    foreach (gameOpsArchSources('Queries') as $path => $source) {
        expect(preg_match('/\bimplements\s+Query\b/', $source))->toBe(1, "{$path} must implement Konventix\\Platform\\Authorization\\Query");
    }
});
