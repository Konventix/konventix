<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * The mirror of Competition's `GameOpsBoundaryTest` (ADR-0004, ADR-0012):
 * GameOps hears Competition and Identity only through their events. A
 * session references its match by plain ULID and resolves players through
 * its own `game_ops_player_accounts`, never through Identity's tables.
 */
it('imports Competition and Identity only through their Events namespaces', function (): void {
    $violations = [];

    foreach (Finder::create()->files()->in(base_path('app-modules/game-ops/src'))->name('*.php') as $file) {
        preg_match_all('/^use\s+(Konventix\\\\(?:Competition|Identity)\\\\[^;\s]+)/m', $file->getContents(), $matches);

        foreach ($matches[1] as $import) {
            if ((explode('\\', $import)[2] ?? null) !== 'Events') {
                $violations[] = str_replace(base_path().'/', '', $file->getRealPath()).' imports '.$import;
            }
        }
    }

    expect($violations)->toBe([], implode("\n", [
        'GameOps may import Competition and Identity only from their Events namespaces (ADR-0004).',
        ...$violations,
    ]));
});
