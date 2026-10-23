<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Admission\Actions\IssueAdmissionClaimLink;
use Konventix\Admission\Actions\RevokeClaimLink;
use Konventix\Admission\Actions\SendClaimLink;
use Konventix\Admission\Data\InviteData;
use Konventix\Admission\Exceptions\AdmissionLockedException;
use Konventix\Admission\Exceptions\EventClosedException;
use Konventix\Admission\Queries\LiveClaimLinkQuery;
use Konventix\Admission\Queries\ManagedAdmissionQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use RuntimeException;

/**
 * Inviting somebody to hold one of the manager's admissions (#292 §4.3,
 * #16 point 1): a bound link is mailed to its address, an unbound one is
 * minted for the manager to copy — the ticket manager rebuilds its URL on
 * every render (`ClaimLinkUrl::urlFor()`), so nothing has to
 * travel back through the session. `destroy()` withdraws whatever live
 * link the admission has — also once the event is over, where it is
 * harmless and lets the buyer tidy up (D-ADM-10, ADR-0092). The admission
 * is found through `ManagedAdmissionQuery` first: somebody else's ticket
 * answers 404 (ADR-0015 R4, addendum §5 #2).
 */
final class InviteController
{
    public function store(Request $request, string $admission, ActionDispatcher $dispatcher): RedirectResponse
    {
        $managed = $dispatcher->query(ManagedAdmissionQuery::class)->whereKey($admission)->firstOrFail();
        $data = InviteData::validateAndCreate($request);
        $userId = (string) $request->user()->getAuthIdentifier();

        try {
            $link = $dispatcher->dispatch(IssueAdmissionClaimLink::class, $managed, $data->email);
        } catch (ModelNotFoundException|AuthorizationDenied $e) {
            // 404 / 403 are answers, not a form error (ADR-0015 step 2):
            // `ModelNotFoundException` is a `RuntimeException` too.
            throw $e;
        } catch (AdmissionLockedException|EventClosedException $exception) {
            // ADR-0085: the manager may know what holds their own ticket;
            // D-ADM-10 (ADR-0092): and that the event is over.
            throw ValidationException::withMessages(['email' => $exception->getMessage()]);
        } catch (RuntimeException) {
            // `IssueAdmissionClaimLink` refuses a held or revoked admission
            // with a plain RuntimeException; to the manager that is a form
            // error, not a crash.
            throw ValidationException::withMessages(['email' => __('This ticket cannot be offered right now.')]);
        }

        $sent = $dispatcher->dispatch(SendClaimLink::class, $link, $managed, $userId);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $sent
                ? __('Invitation sent to :email.', ['email' => (string) $data->email])
                : ($data->email === null
                    ? __('Invite link ready to copy.')
                    : __('The link was created but the mail could not be sent — copy it instead.')),
        ]);

        return back();
    }

    public function destroy(string $admission, ActionDispatcher $dispatcher): RedirectResponse
    {
        $managed = $dispatcher->query(ManagedAdmissionQuery::class)->whereKey($admission)->firstOrFail();

        $link = $dispatcher->query(LiveClaimLinkQuery::class, (string) $managed->getKey())->first();

        if ($link !== null) {
            $dispatcher->dispatch(RevokeClaimLink::class, $link);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The invitation was withdrawn.')]);

        return back();
    }
}
