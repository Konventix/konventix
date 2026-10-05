<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * ADR-0015 throughout Agenda (spec Part D, slice 10): the GameOps standard.
 * Every write is an AuthorizingAction reached through the dispatcher, every
 * console and public read a Query, and a controller neither checks a gate
 * itself nor reaches past the Query to a model.
 *
 * Read from source text like `tests/Unit/ArchitectureTest.php`, so a new
 * file is covered the moment it exists. Presenters (`Programme\*`) shape what
 * a Query returned; they are not a second way to read rows for a controller
 * to authorize through.
 *
 * @return array<string, string> relative path => contents
 */
function agendaArchSources(string $relative): array
{
    $path = base_path('app-modules/agenda/src/'.$relative);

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

it('makes every Agenda action an authorizing action with a row rule', function (): void {
    $violations = [];

    foreach (agendaArchSources('Actions') as $path => $source) {
        if (str_contains($path, '/Actions/Concerns/')) {
            continue;
        }

        if (preg_match('/^final\s+class\s+\w+[^{]*\bimplements\b(?=[^{]*\bAuthorizesRows\b)(?=[^{]*\bAuthorizingAction\b)/m', $source) !== 1) {
            $violations[] = $path;
        }
    }

    expect(agendaArchSources('Actions'))->not->toBeEmpty();
    expect($violations)->toBe([], "Every class in agenda/src/Actions implements AuthorizesRows and AuthorizingAction (ADR-0015):\n".implode("\n", $violations));
});

it('keeps Agenda controllers on the dispatcher', function (): void {
    $models = array_map(
        static fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
        array_keys(agendaArchSources('Models')),
    );
    $violations = [];

    foreach (agendaArchSources('Http/Controllers') as $path => $source) {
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

    expect(agendaArchSources('Http/Controllers'))->not->toBeEmpty()
        ->and($models)->not->toBeEmpty();
    expect($violations)->toBe([], implode("\n", $violations));
});

it('runs every Agenda read through a Query', function (): void {
    expect(agendaArchSources('Queries'))->not->toBeEmpty();

    foreach (agendaArchSources('Queries') as $path => $source) {
        expect(preg_match('/\bimplements\s+Query\b/', $source))->toBe(1, "{$path} must implement Konventix\\Platform\\Authorization\\Query");
    }
});
