<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\ClaimAdmission;
use Konventix\Admission\Exceptions\AdmissionLockedException;
use Konventix\Admission\Exceptions\ClaimLinkNotClaimableException;
use Konventix\Admission\Exceptions\EventClosedException;
use Konventix\Admission\Queries\ClaimLinkQuery;
use Konventix\Admission\Queries\HeldAdmissionsQuery;
use Konventix\Admission\Support\BuildClaimLanding;
use Konventix\Admission\Support\EventClosing;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * Redeems a claim link (ADR-0032).
 *
 * Two guards stack, mirroring Registration's waitlist claim: `signed`
 * validates the URL's signature and its expiry, and `auth` requires an
 * account — D-REG-08 settled that people hold accounts in Phase 1, and a
 * claimed admission has to point at a real identity rather than a name typed
 * into a box.
 *
 * The signature's expiry and the link row's `expires_at` are the same
 * timestamp by construction (`ClaimLinkUrl::urlFor()`), so the two
 * cannot disagree — but the Action re-checks the row anyway, since a link can
 * be revoked or claimed long before its signature lapses.
 *
 * Every failure surfaces as one 410 — a locked ticket's (ADR-0085) and that
 * of an event which is over (D-ADM-10, ADR-0092) too. Distinguishing
 * "already claimed" from "not your address" would tell whoever holds a
 * forwarded link something about the other people on the booking. That is also why the link is read
 * through `ClaimLinkQuery`, which is not an own-row read (ADR-0015 step 2):
 * the claimant holds nothing yet.
 */
final class ClaimController
{
    /**
     * The landing page (#292 §4.5): what is on offer, before the button
     * that takes it. Same signed URL as `store()` — the GET and the POST
     * share a path, and a signature covers path and query, never the
     * method — so the page posts to its own address. A dead link is the
     * same 410 the POST answers, for the same reason.
     */
    public function show(Request $request, string $link, ActionDispatcher $dispatcher, BuildClaimLanding $landing): Response
    {
        $row = $dispatcher->query(ClaimLinkQuery::class)->whereKey($link)->first();

        abort_if($row === null || ! $row->isClaimable(), 410, __('This claim link is no longer usable.'));

        $admission = $row->admission()->firstOrFail();

        abort_if($admission->holder_user_id !== null, 410, __('This claim link is no longer usable.'));

        // D-ADM-10, ADR-0092: a link opened after the event is over is dead
        // like an expired one.
        abort_if(EventClosing::isClosed($admission->brand_id, $admission->event_id), 410, __('This claim link is no longer usable.'));

        $alreadyHolderOfAnother = $dispatcher->query(HeldAdmissionsQuery::class)
            ->where('event_id', $admission->event_id)
            ->exists();

        return Inertia::render(
            'admission/claim/Show',
            $landing->build($row, $admission, $alreadyHolderOfAnother, $request->fullUrl())->toArray(),
        );
    }

    public function store(Request $request, string $link, ActionDispatcher $dispatcher): RedirectResponse
    {
        $user = $request->user();

        try {
            $admission = $dispatcher->dispatch(
                ClaimAdmission::class,
                linkId: $link,
                claimantUserId: (string) $user->getKey(),
                claimantEmail: $user->email,
            );
        } catch (ClaimLinkNotClaimableException|AdmissionLockedException|EventClosedException) {
            abort(410, __('This claim link is no longer usable.'));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The ticket is now yours.')]);

        return to_route('admission.tickets.show', ['admission' => $admission->id]);
    }
}
