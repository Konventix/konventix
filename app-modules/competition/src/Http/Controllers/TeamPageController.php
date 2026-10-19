<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Http\Controllers\Concerns\ReadsPublicPages;
use Konventix\Competition\Pages\TournamentPages;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Caching\GuestPageCache;

/**
 * A team's page (design §10): its roster and its matches across the event.
 * Public, and reached from a competition the team is entered in; the event
 * and the competition through the public Queries (ADR-0015 step 4, R27),
 * a team that is not entered there is the reader's 404.
 */
final class TeamPageController
{
    use ReadsPublicPages;

    public function __invoke(Request $request, string $slug, string $competition, string $team, TournamentPages $pages, ActionDispatcher $dispatcher): Response
    {
        $reader = $this->reader($request, $dispatcher);
        $event = $this->publicEvent($reader, $slug);
        $page = $pages->teamPage($event, $this->publicCompetition($reader, $event, $competition), $team);

        // A live page polls faster than the guest page cache expires.
        if ($page->pollSeconds !== null) {
            GuestPageCache::doNotCache($request);
        }

        return Inertia::render('competition/Team', [
            'page' => $page,
        ]);
    }
}
