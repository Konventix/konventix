<?php

declare(strict_types=1);

namespace Konventix\Admission\Hub;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Data\ActiveEventData;

/**
 * The hub's `admission.my-ticket-link` (design §5.2, #341): where the
 * ticket page is, and nothing else. The operator decided 2026-09-24,
 * confirmed twice, that no QR sits on the hub at all — a code everybody
 * standing around can see is unsafe — so this closure answers a URL, not
 * a payload: `Hub\MyTicketCard` and `Data\MyTicketCardData` are gone, and
 * with them the hub's own `IssueAdmissionToken::current()` call — opening
 * `/live` no longer mints an entrance token (#310's hub half; the ticket
 * page still does, on its own request).
 *
 * The URL still has to be the viewer's *own* ticket, not merely the active
 * event's: `ActiveEventData::$admissionId` is a fact mirrored in from
 * another module's projection, and a stale or bad replay would otherwise
 * point this link at somebody else's admission. So the lookup asks Admission's
 * own table for a holder match, the same guard `MyTicketCard` used before
 * it — no holder match, no link, and `HubLink`'s own contract makes null the
 * ordinary way for a link to withdraw itself (unlike `HubCard`'s payload
 * closure, which had to throw for `HubPage`'s guard to drop it).
 *
 * `static fn`, and this class resolved inside it: the registry is a
 * singleton that outlives the request under Octane, and a closure
 * capturing `$this` would pin the provider — with its container — in the
 * worker's memory (`.ai/rules/providers.md`).
 */
final class MyTicketLink
{
    public function __invoke(ActiveEventData $event, Authenticatable $user): ?string
    {
        $admission = Admission::query()
            ->whereKey($event->admissionId)
            ->where('holder_user_id', $user->getAuthIdentifier())
            ->first();

        if ($admission === null) {
            return null;
        }

        // Relative: the hub is rendered under the brand's own host and
        // Inertia follows it as a client-side visit.
        return route('admission.tickets.show', $admission->id, absolute: false);
    }
}
