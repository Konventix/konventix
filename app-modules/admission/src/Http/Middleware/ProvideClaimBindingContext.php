<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionClaimLink;
use Konventix\Platform\Legal\ActBindingContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Names the act behind a claim link for the `require-contract-consent` gate
 * (ADR-0066 §6.5, GitLab #380): accepting a ticket for *this* event.
 *
 * Sits between `signed` and the gate on both claim routes. Without it the
 * gate only knows the brand, and a contract text bound to the claimed
 * admission's event would never be asked — the claim has no consent slot of
 * its own, so the gate is the only place the text can be agreed to.
 *
 * The bag carries the brand and the event and nothing else. An admission
 * remembers its entry conditions as a snapshot of keys and labels, not the
 * Registration ids a binding targets, and it carries no registration type at
 * all; asking Registration for either would cross the boundary this hand-off
 * exists to avoid (ADR-0004). A text bound to a type or a condition is
 * therefore not asked here — it was the registration's to ask.
 *
 * A link that does not resolve to a claimable, holder-less admission
 * attaches nothing: the gate then asks what it always asked, and the
 * controller answers with its usual 410. A dead link must not be able to
 * raise a consent screen for an event it no longer leads to.
 */
final class ProvideClaimBindingContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $link = $request->route('link');

        /** @var AdmissionClaimLink|null $row */
        $row = is_string($link) ? AdmissionClaimLink::query()->whereKey($link)->first() : null;

        if ($row !== null && $row->isClaimable()) {
            /** @var Admission|null $admission */
            $admission = Admission::query()->find($row->admission_id);

            if ($admission !== null && $admission->holder_user_id === null) {
                ActBindingContext::attach($request, [
                    'brand_id' => $admission->brand_id,
                    'event_id' => $admission->event_id,
                ]);
            }
        }

        return $next($request);
    }
}
