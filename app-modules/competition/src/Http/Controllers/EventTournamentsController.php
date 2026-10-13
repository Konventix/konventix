<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Pages\TournamentPages;
use Konventix\Platform\Caching\GuestPageCache;

/**
 * `/events/{slug}/tournaments` (design §10): every competition of the event
 * that is not a draft. Public — no account needed to read a programme.
 *
 * The slug resolves against Competition's own `EventSummary` (ADR-0004); an
 * event of another brand, or one this module has never been told about, is a
 * 404.
 */
final class EventTournamentsController
{
    public function __invoke(Request $request, string $slug, TournamentPages $pages): Response
    {
        $page = $pages->indexProps($pages->event($slug));

        // A live page polls faster than the guest page cache expires.
        if ($page['pollSeconds'] !== null) {
            GuestPageCache::doNotCache($request);
        }

        return Inertia::render('competition/EventTournaments', [
            'page' => $page,
        ]);
    }
}
