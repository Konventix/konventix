<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/** The source with comments and docblocks removed: prose may name a model or `Gate::`, code may not. */
function commerceWithoutComments(string $source): string
{
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    return $code;
}

/**
 * ADR-0015 throughout Commerce (spec `2026-10-07-commerce-adr-0015-conversion-design.md`
 * §4): every write an AuthorizingAction through the dispatcher, every read a
 * controller makes a Query, and no controller — console, buyer, public or
 * webhook — checks a gate itself or reaches past the Query to a model. Read
 * from source text, so a new file is covered the moment it exists.
 *
 * @return array<string, string> relative path => contents
 */
function commerceArchSources(string $relative): array
{
    $path = base_path('app-modules/commerce/src/'.$relative);

    if (! is_dir($path)) {
        return [];
    }

    $files = [];

    foreach (Finder::create()->files()->in($path)->name('*.php') as $file) {
        $files[str_replace(base_path().'/', '', (string) $file->getRealPath())] = commerceWithoutComments($file->getContents());
    }

    ksort($files);

    return $files;
}

it('makes every Commerce action an authorizing action', function (): void {
    $violations = [];

    foreach (commerceArchSources('Actions') as $path => $source) {
        if (str_contains($path, '/Actions/Concerns/')) {
            continue;
        }

        if (preg_match('/^final\s+class\s+\w+[^{]*\bimplements\b[^{]*\bAuthorizingAction\b/m', $source) !== 1) {
            $violations[] = $path;
        }
    }

    expect(commerceArchSources('Actions'))->not->toBeEmpty();
    expect($violations)->toBe([], "Every class in commerce/src/Actions implements AuthorizingAction (ADR-0015):\n".implode("\n", $violations));
});

it('keeps Commerce controllers on the dispatcher', function (): void {
    $models = array_map(
        static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
        array_keys(commerceArchSources('Models')),
    );
    $violations = [];

    foreach (commerceArchSources('Http/Controllers') as $path => $source) {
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

    expect(commerceArchSources('Http/Controllers'))->not->toBeEmpty()
        ->and($models)->not->toBeEmpty();
    expect($violations)->toBe([], implode("\n", $violations));
});

it('makes every Commerce query a Query', function (): void {
    $violations = [];

    foreach (commerceArchSources('Queries') as $path => $source) {
        if (preg_match('/\bimplements\s+Query\b/', $source) !== 1) {
            $violations[] = $path;
        }
    }

    expect(commerceArchSources('Queries'))->not->toBeEmpty();
    expect($violations)->toBe([], "Every class in commerce/src/Queries implements Query (ADR-0015):\n".implode("\n", $violations));
});

it('names every Commerce system actor commerce:<what>', function (): void {
    $violations = [];

    foreach (commerceArchSources('') as $path => $source) {
        preg_match_all("/Actor::system\\(\\s*'([^']*)'/", $source, $matches);

        foreach ($matches[1] as $name) {
            if (preg_match('/^commerce:[a-z0-9-]+$/', $name) !== 1) {
                $violations[] = "{$path} dispatches as '{$name}'";
            }
        }
    }

    expect($violations)->toBe([], implode("\n", $violations));
});

it('keeps the unchecked OpenCart doorway closed (#436)', function (): void {
    // The needle is assembled so this file does not match itself.
    $needle = 'OpenCart::'.'for(';
    $violations = [];

    foreach (['src', 'tests'] as $dir) {
        foreach (Finder::create()->files()->in(base_path('app-modules/commerce/'.$dir))->name('*.php') as $file) {
            if (str_contains(commerceWithoutComments($file->getContents()), $needle)) {
                $violations[] = $file->getRelativePathname();
            }
        }
    }

    expect($violations)->toBe([], "OpenCart has no static doorway; use the dispatcher or app(OpenCart::class)->handle():\n".implode("\n", $violations));
});
