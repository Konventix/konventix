<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Teams\InviteCode;
use Konventix\Competition\Teams\UnnamedTicketOffer;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;

/**
 * Join by invite code (design §5.2, §10's `/my/tournaments/join`) — the only
 * self-service way onto a roster.
 *
 * The form accepts a prefilled `code` query parameter so a captain can paste
 * a whole link into Discord rather than a code people have to retype. The
 * code is normalized before it is looked up, because a code typed from a
 * phone arrives lower case, with spaces, and sometimes with a zero where the
 * alphabet only ever had an `O`.
 *
 * **The refusal names its reason once the code matches a team** (D-CMP-60,
 * #776): team full (with the competition and its team size), already
 * playing in a competition for another team, no ticket in one's own name,
 * signup of a competition closed, already on the team. A code that matches
 * no team gets one short sentence that says nothing else. The join is
 * throttled per account (`throttle:competition-participant`) and a code has
 * 40 bits, so the form is not an oracle in practice.
 *
 * The linked-account rule (design §5.6) keeps its own answer: it tells the
 * person what to do, and the page shows the link to the account settings
 * beside it (the `linkedAccount` key). The check runs after every other one
 * (`MaintainsTeamRoster`), so it only reaches somebody the code would
 * otherwise have let in.
 *
 * Copy is German (ADR-0001).
 */
final class TeamJoinController
{
    /**
     * D-CMP-49: a person who bought their own ticket and never named
     * themselves on it holds none and would be refused; the form offers the
     * one click on Admission's "this one is mine" for every event of the
     * brand where that is so.
     */
    public function show(Request $request, UnnamedTicketOffer $offer): Response
    {
        $user = $request->user();

        return Inertia::render('competition/my/Join', [
            'code' => InviteCode::normalize((string) $request->query('code', '')),
            'unnamedTickets' => $user === null ? [] : $offer->onBrand(
                (string) app(BrandContext::class)->currentOrFail()->getKey(),
                (string) $user->getAuthIdentifier(),
            ),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $validated = $request->validate([
            // Long enough for a code typed with spaces or dashes; the Action
            // normalizes it down to eight characters before looking it up.
            'code' => ['required', 'string', 'max:32'],
        ]);

        $user = $request->user();
        abort_if($user === null, 403);

        try {
            $dispatcher->dispatch(
                JoinTeamByCode::class,
                (string) app(BrandContext::class)->currentOrFail()->getKey(),
                $validated['code'],
                (string) $user->getAuthIdentifier(),
            );
        } catch (CompetitionEntryException $e) {
            $provider = $e->missingLinkedProvider();

            if ($provider !== null) {
                return back()->withErrors([
                    'code' => __('This team needs you to have a linked :provider account. Link it, then enter the code again.', [
                        'provider' => $provider->label(),
                    ]),
                    'linkedAccount' => $provider->label(),
                ]);
            }

            return back()->withErrors([
                'code' => $e->joinMessage(),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('You are now on the team.')]);

        return to_route('competition.my.tournaments');
    }
}
