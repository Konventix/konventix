<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * The roster's buttons and fields speak through the one catalogue every module
 * shares (ADR-0068): a bare English key resolves to whichever German some
 * module gave it. "Release" was support's "Version" (the build a feedback
 * report names) and "Start" was the event's and competition's verb "Starten",
 * so a shift's Release button read "Version" and its start field "Starten".
 * Staffing therefore keeps its own, unambiguous keys.
 */

/** @return array<string, string> the German catalogue as the browser merges it: root first, then every module */
function staffingLabelsGerman(): array
{
    $merged = [];

    foreach ([base_path('lang/de.json'), ...glob(base_path('app-modules/*/lang/de.json'))] as $file) {
        $merged = [...$merged, ...json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)];
    }

    return $merged;
}

it('gives the roster\'s release button and time fields their own German', function (): void {
    $german = staffingLabelsGerman();

    expect($german['Release from shift'])->toBe('Austragen')
        ->and($german['Start time'])->toBe('Beginn')
        ->and($german['End time'])->toBe('Ende');
});

it('keeps those three lines in the staffing catalogue itself, not in a module that may rename them', function (): void {
    $own = json_decode((string) file_get_contents(base_path('app-modules/staffing/lang/de.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($own)->toHaveKeys(['Release from shift', 'Start time', 'End time']);
});

it('does not ask the shared catalogue for the bare words Release, Start and End', function (): void {
    $offenders = [];

    foreach ((new Finder)->files()->in(base_path('app-modules/staffing/resources/js'))->name(['*.vue', '*.ts'])->notName('*.test.ts') as $file) {
        if (preg_match_all('/(?<![\w$])(?:\$t|trans)\(\s*([\'"`])(Release|Start|End)\1/', $file->getContents(), $m)) {
            foreach ($m[2] as $key) {
                $offenders[] = "{$file->getRelativePathname()}: {$key}";
            }
        }
    }

    expect($offenders)->toBe([]);
});
