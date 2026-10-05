<?php

declare(strict_types=1);

/**
 * Competition's TODO asks for this outright: "Add an arch test proving
 * Competition imports no GameOps class."
 *
 * It matters more than a usual boundary test: GameOps is the one module
 * Competition talks to in both directions, and only events may carry that.
 * Competition emits `MatchScheduled` and `MatchFinished`, GameOps listens;
 * GameOps emits its catalogue and session events, Competition listens.
 *
 * @return list<array{path: string, contents: string}>
 */
function competitionSourceFiles(): array
{
    $directory = new RecursiveDirectoryIterator(
        base_path('app-modules/competition/src'),
        FilesystemIterator::SKIP_DOTS,
    );

    $files = [];

    foreach (new RecursiveIteratorIterator($directory) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = [
                'path' => str_replace(base_path().'/', '', $file->getPathname()),
                'contents' => (string) file_get_contents($file->getPathname()),
            ];
        }
    }

    return $files;
}

it('imports GameOps only through its Events namespace', function (): void {
    // GameOps exists since 0.20.0, and Competition now hears its catalogue
    // and session events (GameOps design §9). Events are the public
    // contract (ADR-0004); anything else — a model, an Action, an enum —
    // would couple Competition to GameOps' internals.
    $violations = [];

    foreach (competitionSourceFiles() as $file) {
        if (preg_match('/^use\s+Konventix\\\\GameOps\\\\(?!Events\\\\)/m', $file['contents']) === 1) {
            $violations[] = $file['path'];
        }
    }

    expect($violations)->toBe([], implode("\n", [
        'Competition may import GameOps only from Konventix\GameOps\Events\ (ADR-0004, ADR-0012).',
        '',
        ...$violations,
    ]));
});

it('references a GameOps game only as a plain ULID', function (): void {
    // ADR-0024: "Discipline references the game by GameOps game ULID rather
    // than Competition storing game_id directly" as a foreign relation. A
    // belongsTo here would be the coupling ADR-0004 forbids.
    $discipline = (string) file_get_contents(
        base_path('app-modules/competition/src/Models/Discipline.php')
    );

    expect($discipline)->not->toContain('belongsTo(Game')
        ->and($discipline)->toContain('game_id');
});

it('keeps the GameOps-facing events free of anything but scalars and ULIDs', function (): void {
    // GameOps is written against these payloads even though it does not exist
    // yet, so they must not drift into carrying models (ADR-0004).
    foreach (['MatchScheduled', 'MatchFinished', 'MatchCancelled'] as $event) {
        $source = (string) file_get_contents(
            base_path("app-modules/competition/src/Events/{$event}.php")
        );

        expect($source)->not->toContain('Konventix\\Competition\\Models');
    }
});

it('never imports an Identity model, only Identity events', function (): void {
    // #297 acceptance criterion 3, and design §10: "every page shows names
    // from ParticipantProfile, never from Identity". Identity owns accounts;
    // the profile of record travels on `UserProfileUpdated` (ADR-0051 §6) and
    // is projected into this module's own read model.
    //
    // The `Konventix\Identity\Events\` import is the sanctioned exception —
    // events are the public contract between modules (ADR-0004) — so this
    // test forbids the *models* namespace precisely, not the whole vendor.
    $violations = [];

    foreach (competitionSourceFiles() as $file) {
        if (preg_match('/^use\s+Konventix\\\\Identity\\\\Models\\\\/m', $file['contents']) === 1) {
            $violations[] = $file['path'];
        }
    }

    expect($violations)->toBe([], implode("\n", [
        'Competition must never import an Identity model. Users are referenced',
        'by plain ULID (ADR-0014) and their names come from ParticipantProfile,',
        'projected from UserProfileUpdated (ADR-0004, design §10).',
        '',
        ...$violations,
    ]));
});

it('keeps the roster-carrying events free of anything but scalars and ULIDs', function (): void {
    // `EntrantRegistered` and `EntrantWithdrawn` gained `member_user_ids`
    // (#297). A roster is a list of ULIDs and must stay one: the moment a
    // model leaks onto a contract payload, every consumer is coupled to this
    // module's schema (ADR-0004).
    foreach (['EntrantRegistered', 'EntrantWithdrawn'] as $event) {
        $source = (string) file_get_contents(
            base_path("app-modules/competition/src/Events/{$event}.php")
        );

        expect($source)->not->toContain('Konventix\\Competition\\Models')
            ->and($source)->not->toContain('Konventix\\Identity')
            ->and($source)->toContain('final readonly class');
    }
});

it('keeps every Competition contract event final and readonly', function (): void {
    // ADR-0004: a payload a consumer can mutate is not a contract. Cheap to
    // assert here, and it catches the event somebody adds in a hurry.
    $directory = new DirectoryIterator(base_path('app-modules/competition/src/Events'));

    foreach ($directory as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        // `toContain()` is variadic — a second string is a second needle,
        // not a failure message — so the message rides on `toBeTrue()`.
        expect(str_contains((string) file_get_contents($file->getPathname()), 'final readonly class'))
            ->toBeTrue("{$file->getFilename()} must declare a final readonly class.");
    }
});

it('keeps every GameOps contract event final, readonly and free of models, the session-closed one included (#423)', function (): void {
    $directory = base_path('app-modules/game-ops/src/Events');
    $found = [];

    foreach (new DirectoryIterator($directory) as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());
        $found[] = $file->getBasename('.php');

        expect(str_contains($source, 'final readonly class'))->toBeTrue("{$file->getFilename()} must declare a final readonly class.")
            ->and(str_contains($source, 'Konventix\\GameOps\\Models'))->toBeFalse("{$file->getFilename()} must carry no model.");
    }

    expect($found)->toContain('MatchSessionClosed', 'MatchSessionFailed', 'MatchSessionLive', 'SessionRecovered');
});
