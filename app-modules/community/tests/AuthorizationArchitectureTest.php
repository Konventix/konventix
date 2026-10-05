<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Spec D1: ADR-0015 throughout Community, the GameOps standard. Every write
 * is an AuthorizingAction reached through the dispatcher, every controller
 * read a Query, and a controller neither checks a gate itself nor reaches
 * past the Query to a model. Read from source text, like GameOps' copy.
 *
 * @return array<string, string> relative path => contents
 */
function communityArchSources(string $relative): array
{
    $path = base_path('app-modules/community/src/'.$relative);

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

it('makes every Community action an authorizing action', function (): void {
    $violations = [];

    foreach (communityArchSources('Actions') as $path => $source) {
        if (str_contains($path, '/Actions/Concerns/')) {
            continue;
        }

        if (preg_match('/^final\s+class\s+\w+[^{]*\bimplements\b[^{]*\bAuthorizingAction\b/m', $source) !== 1) {
            $violations[] = $path;
        }
    }

    expect(communityArchSources('Actions'))->not->toBeEmpty();
    expect($violations)->toBe([], "Every class in community/src/Actions implements AuthorizingAction (spec D1):\n".implode("\n", $violations));
});

it('keeps Community controllers on the dispatcher', function (): void {
    $models = array_map(
        static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
        array_keys(communityArchSources('Models')),
    );
    $violations = [];

    foreach (communityArchSources('Http/Controllers') as $path => $source) {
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

    expect(communityArchSources('Http/Controllers'))->not->toBeEmpty()
        ->and($models)->not->toBeEmpty();
    expect($violations)->toBe([], implode("\n", $violations));
});

it('runs every Community controller read through a Query', function (): void {
    expect(communityArchSources('Queries'))->not->toBeEmpty();

    foreach (communityArchSources('Queries') as $path => $source) {
        expect(preg_match('/\bimplements\s+Query\b/', $source))->toBe(1, "{$path} must implement Konventix\\Platform\\Authorization\\Query");
    }
});

it('lets listeners, commands and subject types reach Community actions only as a named system actor', function (): void {
    $violations = [];

    foreach (['Listeners', 'Console', 'Interactions', 'Hub', 'Rooms'] as $directory) {
        foreach (communityArchSources($directory) as $path => $source) {
            if (str_contains($source, '->dispatch(') && ! str_contains($source, "Actor::system('community:")) {
                $violations[] = "{$path} dispatches without Actor::system('community:…')";
            }
        }
    }

    expect($violations)->toBe([], implode("\n", $violations));
});
