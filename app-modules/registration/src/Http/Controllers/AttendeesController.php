<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Attendees\PublicAttendees;
use Konventix\Registration\Data\AttendeeData;
use Konventix\Registration\Data\EventAttendeesData;
use Konventix\Registration\Models\Registrant;
use Konventix\Registration\Queries\PublicAttendeesQuery;

/**
 * The attendees page behind the landing-page card (ADR-0064 §7): every
 * name the viewer may see, paginated, on the brand host.
 *
 * Addressed by the event's slug and resolved through this module's own
 * `EventSummary` — never Event's model (ADR-0004). It answers 404 before it
 * answers "sign in": an event the landing page would 404 on, or one whose
 * switch is `off`, does not exist as far as a guest is told, so a login
 * redirect cannot reveal it. Only a `members` list on a visible event asks
 * a guest to sign in.
 *
 * The event is read through `PublicAttendeesQuery` as the public reader
 * `registration:public` (ADR-0015 step 2 R1) — an `off` list is absent from
 * it, which is the 404.
 */
final class AttendeesController
{
    public function index(Request $request, string $slug, ActionDispatcher $dispatcher): Response|RedirectResponse
    {
        $summary = $dispatcher->as(Actor::system('registration:public'))
            ->query(PublicAttendeesQuery::class)
            ->where('slug', $slug)
            ->visibleOnLanding()
            ->firstOrFail();

        $signedIn = $request->user() !== null;

        if (! $summary->attendeeNamesVisibleTo($signedIn)) {
            return redirect()->guest(route('login'));
        }

        $attendees = PublicAttendees::named($summary->event_id)
            ->paginate(PublicAttendees::PAGE_SIZE)
            ->withQueryString();
        $openable = PublicAttendees::openableAmong($attendees->getCollection());

        return Inertia::render('event/Attendees', [
            'listing' => EventAttendeesData::ofSummary($summary, viewerSignedIn: $signedIn, names: 0),
            'attendees' => $attendees->through(fn (Registrant $registrant): array => AttendeeData::ofRegistrant($registrant, isset($openable[(string) $registrant->getKey()]))->toArray()),
        ]);
    }
}
