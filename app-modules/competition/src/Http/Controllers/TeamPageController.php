<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Pages\TournamentPages;
use Konventix\Platform\Caching\GuestPageCache;

/**
 * A team's page (design §10): its roster and its matches across the event.
 * Public, and reached from a competition the team is entered in; a team that
 * is not entered there is a 404.
 */
final class TeamPageController
{
    public function __invoke(Request $request, string $slug, string $competition, string $team, TournamentPages $pages): Response
    {
        $event = $pages->event($slug);
        $page = $pages->teamPage($event, $pages->competition($event, $competition), $team);

        // A live page polls faster than the guest page cache expires.
        if ($page->pollSeconds !== null) {
            GuestPageCache::doNotCache($request);
        }

        return Inertia::render('competition/Team', [
            'page' => $page,
        ]);
    }
}
