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
 * `/events/{slug}/tournaments` (design §10): every competition of the event
 * that is not a draft. Public — no account needed to read a programme. The
 * event is read through `PublicEventQuery` (ADR-0015 step 4, R27); an event
 * of another brand, a non-public one, or one this module has never been
 * told about, is a 404.
 */
final class EventTournamentsController
{
    use ReadsPublicPages;

    public function __invoke(Request $request, string $slug, TournamentPages $pages, ActionDispatcher $dispatcher): Response
    {
        $page = $pages->indexProps($this->publicEvent($this->reader($request, $dispatcher), $slug));

        // A live page polls faster than the guest page cache expires.
        if ($page['pollSeconds'] !== null) {
            GuestPageCache::doNotCache($request);
        }

        return Inertia::render('competition/EventTournaments', [
            'page' => $page,
        ]);
    }
}
