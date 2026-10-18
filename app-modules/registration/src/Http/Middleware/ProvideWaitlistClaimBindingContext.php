<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Konventix\Platform\Legal\ActBindingContext;
use Konventix\Registration\Enums\WaitlistState;
use Konventix\Registration\Models\WaitlistEntry;
use Symfony\Component\HttpFoundation\Response;

/**
 * Names the act behind a waitlist offer for the `require-contract-consent`
 * gate (ADR-0066 §6.5, GitLab #380): concluding a registration of *this*
 * type at *this* event.
 *
 * Sits between `signed` and the gate on the claim route. The claim calls
 * `SubmitRegistration` directly and shows no `registration.consent` slot, so
 * the gate is the only place a contract text bound to the entry's event or
 * registration type can be agreed to — without this bag it only knows the
 * brand and would never ask for one.
 *
 * The bag is the event and the registration type, in the shape
 * `SubmitRegistration` already hands Compliance (`event_id`,
 * `registration_type_ids`). No entry conditions: a waitlist conversion
 * asserts none of its own, and naming the type's conditions here would ask
 * for texts the conversion never records against.
 *
 * Only an entry that is the requester's own open offer gets a bag. Anything
 * else attaches nothing — the gate asks what it always asked and the
 * controller answers with its usual 404 or 410 — so a forwarded or stale
 * link cannot raise a consent screen about somebody else's event.
 */
final class ProvideWaitlistClaimBindingContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $entry = $request->route('entry');
        $userId = $request->user()?->getAuthIdentifier();

        /** @var WaitlistEntry|null $model */
        $model = is_string($entry) ? WaitlistEntry::query()->find($entry) : null;

        if ($model !== null
            && $userId !== null
            && $model->registrant_user_id === (string) $userId
            && $model->state === WaitlistState::Offered) {
            ActBindingContext::attach($request, [
                'brand_id' => $model->brand_id,
                'event_id' => $model->event_id,
                'registration_type_ids' => [$model->registration_type_id],
            ]);
        }

        return $next($request);
    }
}
