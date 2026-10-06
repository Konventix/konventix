<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * ADR-0015 throughout Gallery (spec Part D, slice 10): every write an
 * AuthorizingAction through the dispatcher, every controller read a Query
 * (the protected-media route included), and a controller neither checks a gate
 * itself nor reaches past the Query to a model. Read from source text, so a
 * new file is covered the moment it exists. `Access\*` are presenters and
 * audience rules that Queries and blocks build on, not controllers.
 *
 * @return array<string, string> relative path => contents
 */
function galleryArchSources(string $relative): array
{
    $path = base_path('app-modules/gallery/src/'.$relative);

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

it('makes every Gallery action an authorizing action with a row rule', function (): void {
    $violations = [];

    foreach (galleryArchSources('Actions') as $path => $source) {
        if (str_contains($path, '/Actions/Concerns/')) {
            continue;
        }

        if (preg_match('/^final\s+class\s+\w+[^{]*\bimplements\b(?=[^{]*\bAuthorizesRows\b)(?=[^{]*\bAuthorizingAction\b)/m', $source) !== 1) {
            $violations[] = $path;
        }
    }

    expect(galleryArchSources('Actions'))->not->toBeEmpty();
    expect($violations)->toBe([], "Every class in gallery/src/Actions implements AuthorizesRows and AuthorizingAction (ADR-0015):\n".implode("\n", $violations));
});

it('keeps Gallery controllers on the dispatcher', function (): void {
    $models = array_map(
        static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
        array_keys(galleryArchSources('Models')),
    );
    $violations = [];

    foreach (galleryArchSources('Http/Controllers') as $path => $source) {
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

    expect(galleryArchSources('Http/Controllers'))->not->toBeEmpty()
        ->and($models)->not->toBeEmpty();
    expect($violations)->toBe([], implode("\n", $violations));
});

it('runs every Gallery controller read through a Query', function (): void {
    expect(galleryArchSources('Queries'))->not->toBeEmpty();

    foreach (galleryArchSources('Queries') as $path => $source) {
        expect(preg_match('/\bimplements\s+Query\b/', $source))->toBe(1, "{$path} must implement Konventix\\Platform\\Authorization\\Query");
    }
});

it('dispatches the moderation removal as a named system actor', function (): void {
    $source = galleryArchSources('Interactions')['app-modules/gallery/src/Interactions/GalleryImageSubjectType.php'] ?? '';

    expect($source)->toContain("Actor::system('gallery:moderation')")
        ->and($source)->not->toContain('->handle(');
});
