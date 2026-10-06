<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * ADR-0015 throughout Content (spec Part D, slice 10): every write an
 * AuthorizingAction through the dispatcher, every controller read a Query, and
 * a controller neither checks a gate itself nor reaches past the Query to a
 * model. Read from source text, so a new file is covered the moment it exists.
 *
 * @return array<string, string> relative path => contents
 */
function contentArchSources(string $relative): array
{
    $path = base_path('app-modules/content/src/'.$relative);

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

it('makes every Content action an authorizing action with a row rule', function (): void {
    $violations = [];

    foreach (contentArchSources('Actions') as $path => $source) {
        if (str_contains($path, '/Actions/Concerns/')) {
            continue;
        }

        if (preg_match('/^final\s+class\s+\w+[^{]*\bimplements\b(?=[^{]*\bAuthorizesRows\b)(?=[^{]*\bAuthorizingAction\b)/m', $source) !== 1) {
            $violations[] = $path;
        }
    }

    expect(contentArchSources('Actions'))->not->toBeEmpty();
    expect($violations)->toBe([], "Every class in content/src/Actions implements AuthorizesRows and AuthorizingAction (ADR-0015):\n".implode("\n", $violations));
});

it('keeps Content controllers on the dispatcher', function (): void {
    $models = array_map(
        static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
        array_keys(contentArchSources('Models')),
    );
    $violations = [];

    foreach (contentArchSources('Http/Controllers') as $path => $source) {
        foreach (['->authorize(', '->handle('] as $needle) {
            if (str_contains($source, $needle)) {
                $violations[] = "{$path} uses {$needle}";
            }
        }

        if (preg_match('/\bGate::/', $source) === 1) {
            $violations[] = "{$path} uses the Gate facade";
        }

        foreach ($models as $model) {
            if (preg_match('/\b'.preg_quote($model, '/').'::/', $source) === 1) {
                $violations[] = "{$path} queries {$model} directly instead of through a Query";
            }
        }
    }

    expect(contentArchSources('Http/Controllers'))->not->toBeEmpty()
        ->and($models)->not->toBeEmpty();
    expect($violations)->toBe([], implode("\n", $violations));
});

it('runs every Content controller read through a Query', function (): void {
    expect(contentArchSources('Queries'))->not->toBeEmpty();

    foreach (contentArchSources('Queries') as $path => $source) {
        expect(preg_match('/\bimplements\s+Query\b/', $source))->toBe(1, "{$path} must implement Konventix\\Platform\\Authorization\\Query");
    }
});
